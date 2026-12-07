<?php
session_start();
header("Content-Type: application/json; charset=UTF-8");
require_once("conexion.php");

if (!isset($_SESSION["usuario"]["id"])) {
  echo json_encode(["status" => "error", "mensaje" => "Debes iniciar sesión para jugar."]);
  mysqli_close($db);
  exit();
}

$usuarioId = intval($_SESSION["usuario"]["id"]);
$input = file_get_contents("php://input");
$datos = json_decode($input, true) ?? [];
$juego = $datos["juego"] ?? "";

// Función auxiliar para descontar cartas del inventario verificando que existen
function descontarCartas($db, $usuarioId, $listaIds)
{
  $conteo = [];
  foreach ($listaIds as $id) {
    $conteo[$id] = ($conteo[$id] ?? 0) + 1;
  }

  $stmtCheck = mysqli_prepare($db, "SELECT cantidad FROM inventario WHERE usuario_id = ? AND carta_id = ? FOR UPDATE");
  $stmtUpd = mysqli_prepare($db, "UPDATE inventario SET cantidad = cantidad - ? WHERE usuario_id = ? AND carta_id = ?");
  $stmtDel = mysqli_prepare($db, "DELETE FROM inventario WHERE usuario_id = ? AND carta_id = ? AND cantidad <= 0");

  foreach ($conteo as $cartaId => $cantRestar) {
    mysqli_stmt_bind_param($stmtCheck, "is", $usuarioId, $cartaId);
    mysqli_stmt_execute($stmtCheck);
    $fila = mysqli_fetch_assoc(mysqli_stmt_get_result($stmtCheck));

    if (intval($fila["cantidad"] ?? 0) < $cantRestar) {
      mysqli_stmt_close($stmtCheck);
      mysqli_stmt_close($stmtUpd);
      mysqli_stmt_close($stmtDel);
      return false; // No tiene suficientes cartas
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
// MINIJUEGO 1: SWIPE 50/50
// =========================================================================
if ($juego === "swipe") {
  $cartaId = $datos["cartaId"] ?? "";
  $riskLevel = intval($datos["riskLevel"] ?? 1);

  if (empty($cartaId) || $riskLevel < 1 || $riskLevel > 10) {
    echo json_encode(["status" => "error", "mensaje" => "Datos de Swipe inválidos."]);
    mysqli_close($db);
    exit();
  }

  // Leemos el precio real de la carta desde la BD para evitar trampas
  $stmtPrecio = mysqli_prepare($db, "SELECT precio_base FROM cartas WHERE id = ?");
  mysqli_stmt_bind_param($stmtPrecio, "s", $cartaId);
  mysqli_stmt_execute($stmtPrecio);
  $filaCarta = mysqli_fetch_assoc(mysqli_stmt_get_result($stmtPrecio));
  mysqli_stmt_close($stmtPrecio);

  if (!$filaCarta) {
    echo json_encode(["status" => "error", "mensaje" => "La carta no existe en el catálogo."]);
    mysqli_close($db);
    exit();
  }

  $val = floatval($filaCarta["precio_base"]);
  $loseMultiplier = max(0.05, 1 - ($riskLevel * 0.09));
  $winMultiplier = 1 + ($riskLevel * 0.3);

  // El servidor decide el 50/50 real
  $win = (mt_rand(1, 100) > 50);
  $premioDinero = round($win ? ($val * $winMultiplier) : ($val * $loseMultiplier), 2);

  mysqli_begin_transaction($db);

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
    $nuevoSaldo = floatval(mysqli_fetch_assoc(mysqli_stmt_get_result($stmtLeer))["saldo"]);
    mysqli_stmt_close($stmtLeer);
  }

  if ($okCarta && $okSaldo) {
    mysqli_commit($db);
    $_SESSION["usuario"]["saldo"] = $nuevoSaldo;

    echo json_encode([
      "status" => "ok",
      "win" => $win,
      "premioDinero" => $premioDinero,
      "nuevoSaldo" => $nuevoSaldo
    ]);
  } else {
    mysqli_rollback($db);
    echo json_encode(["status" => "error", "mensaje" => "No tienes esa carta en tu inventario o hubo un error."]);
  }

  mysqli_close($db);
  exit();
}

// =========================================================================
// MINIJUEGO 2: CONTRATO (Sacrifica 5 cartas -> Gana 1 carta real de la BD)
// =========================================================================
if ($juego === "contrato") {
  $cartasIds = $datos["cartasIds"] ?? [];

  if (!is_array($cartasIds) || count($cartasIds) !== 5) {
    echo json_encode(["status" => "error", "mensaje" => "Debes seleccionar exactamente 5 cartas."]);
    mysqli_close($db);
    exit();
  }

  // Calculamos el valor total de las 5 cartas desde MySQL
  $totalValue = 0;
  $stmtPrecio = mysqli_prepare($db, "SELECT precio_base FROM cartas WHERE id = ?");
  foreach ($cartasIds as $cId) {
    mysqli_stmt_bind_param($stmtPrecio, "s", $cId);
    mysqli_stmt_execute($stmtPrecio);
    $fila = mysqli_fetch_assoc(mysqli_stmt_get_result($stmtPrecio));
    $totalValue += floatval($fila["precio_base"] ?? 0);
  }
  mysqli_stmt_close($stmtPrecio);

  $roll = mt_rand(1, 100);
  $multiplier = 0.8;
  if ($roll > 95) {
    $multiplier = 5.0; // 5% Jackpot
  } elseif ($roll > 70) {
    $multiplier = 1.5; // 25% Victoria estándar
  }

  $rewardTarget = $totalValue * $multiplier;

  mysqli_begin_transaction($db);

  // 1. Descontar las 5 cartas sacrificadas
  $okSacrificio = descontarCartas($db, $usuarioId, $cartasIds);

  // 2. Buscar en la tabla cartas una carta REAL cuyo precio sea el más cercano a $rewardTarget
  $cartaGanada = null;
  $okPremio = false;

  if ($okSacrificio) {
    $sqlBuscar = "SELECT id, nombre AS name, rareza AS rarity, precio_base AS basePrice, imagen_url AS image, tipo AS type
                      FROM cartas
                      ORDER BY ABS(precio_base - ?) ASC, RAND()
                      LIMIT 1";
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

  if ($okSacrificio && $okPremio && $cartaGanada) {
    mysqli_commit($db);
    echo json_encode([
      "status" => "ok",
      "multiplier" => $multiplier,
      "cartaGanada" => $cartaGanada
    ]);
  } else {
    mysqli_rollback($db);
    echo json_encode(["status" => "error", "mensaje" => "Error al procesar el contrato en la base de datos."]);
  }

  mysqli_close($db);
  exit();
}

echo json_encode(["status" => "error", "mensaje" => "Minijuego no reconocido."]);
mysqli_close($db);
