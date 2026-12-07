<?php
// =========================================================================
// BLOQUE 1: CONFIGURACIÓN INICIAL Y SEGURIDAD DE SESIÓN
// =========================================================================
// 1. Iniciar la sesión (session_start)
// 2. Indicar mediante header() que la respuesta será JSON con UTF-8
// 3. Importar tu conexión a la base de datos (conexion.php)

// 4. Comprobar si existe $_SESSION["usuario"]["id"].
//    - Si NO existe: devolver echo json_encode con status "error" y un mensaje,
//      cerrar la conexión ($db) y cortar la ejecución con exit().
//    - Si SÍ existe: guardar el ID del usuario convertido a entero (intval).
session_start();
header("Content-Type: application/json; charset=UTF-8");
require_once("conexion.php");

if (!isset($_SESSION["usuario"]["id"])) {
  echo json_encode([
    "status" => "error",
    "mensaje" => "No hay ningun usuario logeado"
  ]);
  mysqli_close($db);
  exit();
}

$usuarioId = intval($_SESSION["usuario"]["id"]);


// =========================================================================
// BLOQUE 2: LEER EL PAQUETE JSON QUE ENVÍA upgrade.js
// =========================================================================
// 1. Leer el cuerpo crudo de la petición HTTP con file_get_contents("php://input")
// 2. Decodificar ese texto JSON a un array asociativo de PHP con json_decode(..., true)
// 3. Extraer de ese array qué minijuego se va a jugar ($datos["juego"] ?? "")
$input = file_get_contents("php://input");
$data = json_decode($input, true);
$juego = $data["juego"] ?? "";


// =========================================================================
// BLOQUE 3: FUNCIÓN AUXILIAR PARA DESCONTAR CARTAS DEL INVENTARIO
// (La usarás tanto en Swipe para quitar 1 carta, como en Contrato para quitar 5)
// =========================================================================
// Crea una función: function descontarCartas($db, $usuarioId, $listaIds)
// Dentro de esta función:
//   1. Agrupa los IDs de $listaIds para saber cuántas copias de cada carta hay que restar
//      (por si en Contrato sacrifican 2 cartas repetidas).
//   2. Prepara 3 consultas SQL:
//      a) SELECT cantidad FROM inventario WHERE usuario_id = ? AND carta_id = ? FOR UPDATE
//      b) UPDATE inventario SET cantidad = cantidad - ? WHERE usuario_id = ? AND carta_id = ?
//      c) DELETE FROM inventario WHERE usuario_id = ? AND carta_id = ? AND cantidad <= 0
//   3. Recorre con un foreach cada carta agrupada:
//      - Ejecuta el SELECT y comprueba que la cantidad actual en BD sea >= cantidad a restar.
//        (Si no tiene suficientes, cierra los statements y devuelve false).
//      - Ejecuta el UPDATE para restar la cantidad.
//      - Ejecuta el DELETE por si esa fila se ha quedado a 0 unidades.
//   4. Cierra los 3 statements y devuelve true.
function descontarCartas($db, $usuarioId, $listaIds)
{
  $conteo = [];
  foreach ($listaIds as $id) {
    $conteo[$id] = ($conteo[$id] ?? 0) + 1;
  }

  $stmtCheck = mysqli_prepare($db, "SELECT cantidad FROM inventario WHERE usuario_id = ? AND carta_id = ? FOR UPDATE");
  $stmtUpd = mysqli_prepare($db, "UPDATE inventario SET cantidad = cantidad - ? WHERE usuario_id = ? AND carta_id = ?");
  $stmtDel = mysqli_prepare($db, "DELETE FROM inventario WHERE usuario_id = ? AND carta_id = ? and cantidad <= 0");

  foreach ($conteo as $cartaId => $cantRestar) {
    mysqli_stmt_bind_param($stmtCheck, "is", $usuarioId, $cartaId);
    mysqli_stmt_execute($stmtCheck);
    $fila = mysqli_fetch_assoc(mysqli_stmt_get_result($stmtCheck));

    if (intval($fila["cantidad"] ?? 0) < $cantRestar) {
      mysqli_stmt_close($stmtCheck);
      mysqli_stmt_close($stmtUpd);
      mysqli_stmt_close($stmtDel);
      return false;
    }

    mysqli_stmt_bind_param($stmtUpd, "iis", $cantRestar, $usuarioId, $cartaId);
    if (!mysqli_stmt_execute($stmtUpd)) {
      mysqli_stmt_close($stmtCheck);
      mysqli_stmt_close($stmtUpd);
      mysqli_stmt_close($stmtDel);
      return false;
    }

    mysqli_stmt_bind_param($stmtDel, "is", $usuarioId, $cartaId);
    mysqli_stmt_execute($stmtDel);
  }

  mysqli_stmt_close($stmtCheck);
  mysqli_stmt_close($stmtUpd);
  mysqli_stmt_close($stmtDel);
  return true;
}


// =========================================================================
// BLOQUE 4: LÓGICA DEL MINIJUEGO 1 -> "swipe"
// =========================================================================
// Si $juego === "swipe":
//   1. Recoger de $datos: "cartaId" y "riskLevel" (convertido a entero).
//   2. Validar que cartaId no esté vacío y que riskLevel esté entre 1 y 10.
//   3. Consultar en MySQL el precio_base real de esa carta (SELECT precio_base FROM cartas WHERE id = ?).
//      (Si no existe la carta, devolver JSON error y salir).
if ($juego === "swipe") {
  $cartaId = $data["cartaId"];
  $riskLevel = intval($data["riskLevel"]);

  if (empty($cartaId) || $riskLevel > 10 || $riskLevel < 1) {
    echo json_encode([
      "status" => "error",
      "mensaje" => "Datos del swipe no validos, lo sentimos"
    ]);
    mysqli_close($db);
    exit();
  }

  $stmtPrecio = mysqli_prepare($db, "SELECT precio_base FROM cartas WHERE id = ?");
  mysqli_stmt_bind_param($stmtPrecio, "s", $cartaId);
  mysqli_stmt_execute($stmtPrecio);

  $result = mysqli_fetch_assoc(mysqli_stmt_get_result($stmtPrecio));
  mysqli_stmt_close($stmtPrecio);

  if (!$result) {
    echo json_encode([
      "status" => "error",
      "mensaje" => "Algo salio, no coinciden las id"
    ]);
    mysqli_close($db);
    exit();
  }
  //   4. Calcular en PHP los multiplicadores (igual que en upgrade.js):
  //      - loseMultiplier = max(0.05, 1 - ($riskLevel * 0.09))
  //      - winMultiplier = 1 + ($riskLevel * 0.3)
  //   5. Tirar el dado 50/50 en el servidor: $win = (mt_rand(1, 100) > 50);
  //   6. Calcular $premioDinero según si $win es true o false (redondeado a 2 decimales con round).
  //   7. Iniciar transacción: mysqli_begin_transaction($db);
  //   8. Llamar a tu función descontarCartas($db, $usuarioId, [$cartaId]).
  //   9. Si descontarCartas fue true:
  //      - Ejecutar UPDATE usuarios SET saldo = saldo + ? WHERE id = ? sumando $premioDinero.
  //      - Hacer SELECT saldo FROM usuarios WHERE id = ? para leer el saldo final exacto.
  $valorCarta = floatval($result["precio_base"]);
  $loseMultiplier = max(0.05, 1 - ($riskLevel * 0.09));
  $winMultiplier = 1 + ($riskLevel * 0.3);

  $win = (mt_rand(1, 100) > 50);
  $premioDinero = round($win ? ($valorCarta * $winMultiplier) : ($valorCarta * $loseMultiplier), 2);

  mysqli_begin_transaction($db); //Lo pongo para poder volver atras con los commit

  $okCarta = descontarCartas($db, $usuarioId, [$cartaId]);
  $okSaldo = false;
  $nuevoSaldo = 0;

  if ($okCarta) {
    $stmtSaldo = mysqli_prepare($db, "UPDATE usuarios SET saldo = saldo + ? WHERE id = ?");
    mysqli_stmt_bind_param($stmtSaldo, "di", $premioDinero, $usuarioId);
    $okSaldo = mysqli_stmt_execute($stmtSaldo);
    mysqli_stmt_close($stmtSaldo);

    $stmtLeer = mysqli_prepare($db, "SELECT saldo FROM usuarios WHERE id = ?");
    mysqli_stmt_bind_param($stmtLeer, "i", $usuarioId);
    mysqli_stmt_execute($stmtLeer);
    $filaSaldo = mysqli_fetch_assoc(mysqli_stmt_get_result($stmtLeer));
    $nuevoSaldo = floatval($filaSaldo["saldo"]);
    mysqli_stmt_close($stmtLeer);
  }
  //  10. Comprobar si todo salió bien:
  //      - Si SÍ: mysqli_commit($db), actualizar $_SESSION["usuario"]["saldo"] = $nuevoSaldo,
  //        y devolver echo json_encode con: status "ok", win, premioDinero y nuevoSaldo.
  //      - Si NO: mysqli_rollback($db) y devolver echo json_encode con status "error".
  //  11. Cerrar conexión y exit().

  if ($okSaldo && $okCarta) {
    mysqli_commit($db); //Pongo un commit para por si algo sale mal o bien lo veamos
    $_SESSION["usuario"]["saldo"] = $nuevoSaldo;

    echo json_encode([
      "status" => "ok",
      "win" => $win,
      "premioDinero" => $premioDinero,
      "nuevoSaldo" => $nuevoSaldo,
    ]);
  } else {
    mysqli_rollback($db); //Desahce todos los cambios realizados en la transaccion devolviendolo al ultimo commit que hemos hecho
    echo json_encode([
      "status" => "error",
      "mensaje" => "Algo no salio bien con la carta y el saldo"
    ]);
  }

  mysqli_close($db);
  exit();
}


// =========================================================================
// BLOQUE 5: LÓGICA DEL MINIJUEGO 2 -> "contrato"
// =========================================================================
// Si $juego === "contrato":
//   1. Recoger de $datos el array "cartasIds" y validar que sea un array con exactamente 5 elementos.
//   2. Recorrer los 5 IDs y sumar su precio_base real desde la tabla cartas para obtener $totalValue.

if ($juego === "contrato") {
  $cartasIds =  $data["cartasIds"];
  if (!is_array($cartasIds) || count($cartasIds) !== 5) {
    echo json_encode([
      "status" => "error",
      "mensaje" => "El numero de cartas introducidas no es la correcta, ponga 5 cartas porfavor"
    ]);
    mysqli_close($db);
    exit();
  }

  $totalValue = 0;
  $stmtPrecio = mysqli_prepare($db, "SELECT precio_base FROM cartas WHERE id = ?");
  foreach ($cartasIds as $cId) {
    mysqli_stmt_bind_param($stmtPrecio, "s", $cId);
    mysqli_stmt_execute($stmtPrecio);
    $resultado = mysqli_fetch_assoc(mysqli_stmt_get_result($stmtPrecio));
    $totalValue += floatval($resultado["precio_base"] ?? 0);
  }
  mysqli_stmt_close($stmtPrecio);
  //   3. Tirar el dado de probabilidad con mt_rand(1, 100):
  //      - > 95 -> multiplicador 5.0 (5% Jackpot)
  //      - > 70 -> multiplicador 1.5 (25% Victoria estándar)
  //      - resto -> multiplicador 0.8
  //   4. Calcular el valor objetivo de la carta premio: $rewardTarget = $totalValue * $multiplier.
  //   5. Iniciar transacción: mysqli_begin_transaction($db);
  //   6. Llamar a descontarCartas($db, $usuarioId, $cartasIds) para quitar las 5 cartas sacrificadas.
  //   7. Si fue true:
  //      - Buscar en la tabla cartas una carta REAL cuyo precio se acerque lo máximo posible a $rewardTarget:
  //        "SELECT id, nombre AS name, rareza AS rarity, precio_base AS basePrice, imagen_url AS image, tipo AS type
  //         FROM cartas ORDER BY ABS(precio_base - ?) ASC, RAND() LIMIT 1"
  //      - Insertar esa carta ganada en el inventario del usuario usando:
  //        "INSERT INTO inventario (usuario_id, carta_id, cantidad) VALUES (?, ?, 1) ON DUPLICATE KEY UPDATE cantidad = cantidad + 1"

  $roll = mt_rand(1, 100);
  $multiplier = 0.8;
  if ($roll > 95) {
    $multiplier = 5.0; //5%Jackpot
  } elseif ($roll > 70) {
    $multiplier = 1.5; //25%de vicotria
  }

  $rewardTarget = $totalValue * $multiplier;
  mysqli_begin_transaction($db);

  $okSacrificio = descontarCartas($db, $usuarioId, $cartasIds);
  $cartaGanada = null;
  $okPremio = false;

  if ($okSacrificio) {
    $sqlBuscar = "SELECT id, nombre AS name, rareza AS rarity, precio_base AS basePrice, imagen_url AS image, tipo AS type FROM cartas ORDER BY ABS(precio_base - ?) ASC, RAND() LIMIT 1";
    $stmtBuscar = mysqli_prepare($db, $sqlBuscar);
    mysqli_stmt_bind_param($stmtBuscar, "d", $rewardTarget);
    mysqli_stmt_execute($stmtBuscar);
    $cartaGanada = mysqli_fetch_assoc(mysqli_stmt_get_result($stmtBuscar));

    mysqli_stmt_close($stmtBuscar);

    if ($cartaGanada) {
      $cartaGanada["basePrice"] = floatval($cartaGanada["basePrice"]);
      $stmtAdd = mysqli_prepare($db, "INSERT INTO inventario (usuario_id, carta_id, cantidad) VALUES (?, ?, 1) ON DUPLICATE KEY UPDATE cantidad = cantidad + 1");
      mysqli_stmt_bind_param($stmtAdd, "is", $usuarioId, $cartaGanada["id"]);
      $okPremio = mysqli_stmt_execute($stmtAdd);
      mysqli_stmt_close($stmtAdd);
    }
  }
  //   8. Comprobar si todo salió bien:
  //      - Si SÍ: mysqli_commit($db) y devolver echo json_encode con:
  //        status "ok", multiplier y cartaGanada (asegurándote de pasar basePrice a floatval).
  //      - Si NO: mysqli_rollback($db) y devolver echo json_encode con status "error".
  //   9. Cerrar conexión y exit().
  if ($okSacrificio && $okPremio && $cartaGanada) {
    mysqli_commit($db);
    echo json_encode([
      "status" => "ok",
      "multiplier" => $multiplier,
      "cartaGanada" => $cartaGanada,
    ]);
  } else {
    mysqli_rollback($db);
    echo json_encode([
      "status" => "error",
      "mensaje" => "Algo no salio correctamente en entregar la carta o el premio. Lo sentimos"
    ]);
  }

  mysqli_close($db);
  exit();
}
// =========================================================================
// BLOQUE 6: RESPUESTA POR DEFECTO SI NO COINCIDE NINGÚN JUEGO
// =========================================================================
// Devolver json_encode con status "error" ("Minijuego no reconocido") y cerrar $db.
echo json_encode([
  "status" => "error",
  "mensaje" => "Minijuego inexistente, pon un juego que se pueda jugar"
]);
mysqli_close($db);
