<?php
session_start();
header("Content-Type: application/json; charset=UTF-8");
require_once("conexion.php");

if (!isset($_SESSION["usuario"]["id"])) {
  echo json_encode(["status" => "error", "mensaje" => "Hay que iniciar sesión para comprar."]);
  mysqli_close($db);
  exit();
}

$items = $_SESSION["carrito"] ?? [];

if (empty($items)) {
  echo json_encode(["status" => "error", "mensaje" => "El carrito está vacío."]);
  mysqli_close($db);
  exit();
}

$usuarioId = intval($_SESSION["usuario"]["id"]);

$totalCompra = 0;
foreach ($items as $item) {
  $totalCompra += (floatval($item["price"]) * intval($item["cantidad"]));
}

$stmtSaldo = mysqli_prepare($db, "SELECT saldo FROM usuarios WHERE id = ?");
mysqli_stmt_bind_param($stmtSaldo, "i", $usuarioId);
mysqli_stmt_execute($stmtSaldo);
$resultado = mysqli_fetch_assoc(mysqli_stmt_get_result($stmtSaldo));
mysqli_stmt_close($stmtSaldo);

$saldoActual = floatval($resultado["saldo"] ?? 0);

if ($saldoActual < $totalCompra) {
  echo json_encode(["status" => "error", "mensaje" => "No tienes dinero suficiente, ingresa más dinero."]);
  mysqli_close($db);
  exit();
}

mysqli_begin_transaction($db);

// usuarios
$nuevoSaldo = $saldoActual - $totalCompra;
$stmtUpdSaldo = mysqli_prepare($db, "UPDATE usuarios SET saldo = ? WHERE id = ?");
mysqli_stmt_bind_param($stmtUpdSaldo, "di", $nuevoSaldo, $usuarioId);
$okSaldo = mysqli_stmt_execute($stmtUpdSaldo);
mysqli_stmt_close($stmtUpdSaldo);

//pedidos
$stmtPedido = mysqli_prepare($db, "INSERT INTO pedidos (usuario_id, total) VALUES (?, ?)");
mysqli_stmt_bind_param($stmtPedido, "id", $usuarioId, $totalCompra);
$okPedido = mysqli_stmt_execute($stmtPedido);
$pedidoId = mysqli_insert_id($db);
mysqli_stmt_close($stmtPedido);

//detalle_pedidos e inventario
$stmtDetalle = mysqli_prepare($db, "INSERT INTO detalle_pedidos (pedido_id, carta_id, cantidad, precio_unitario) VALUES (?, ?, ?, ?)");
$stmtInv = mysqli_prepare($db, "INSERT INTO inventario (usuario_id, carta_id, cantidad) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE cantidad = cantidad + VALUES(cantidad)");

$okLineas = true;
foreach ($items as $item) {
  $cartaId = $item["id"];
  $cantidad = intval($item["cantidad"]);
  $precio = floatval($item["price"]);

  mysqli_stmt_bind_param($stmtDetalle, "isid", $pedidoId, $cartaId, $cantidad, $precio);
  mysqli_stmt_bind_param($stmtInv, "isi", $usuarioId, $cartaId, $cantidad);

  if (!mysqli_stmt_execute($stmtDetalle) || !mysqli_stmt_execute($stmtInv)) {
    $okLineas = false;
    break;
  }
}

mysqli_stmt_close($stmtDetalle);
mysqli_stmt_close($stmtInv);

//confirmar o deshacer la transacción y responder en JSON
if ($okSaldo && $okPedido && $okLineas) {
  mysqli_commit($db);
  $_SESSION["usuario"]["saldo"] = $nuevoSaldo;
  $_SESSION["carrito"] = [];

  echo json_encode([
    "status" => "ok",
    "mensaje" => "¡Compra realizada con éxito, a gamblear tus cartas!",
    "nuevoSaldo" => $nuevoSaldo
  ]);
} else {
  mysqli_rollback($db);
  echo json_encode([
    "status" => "error",
    "mensaje" => "Error al hacer el pedido en la base de datos: " . mysqli_error($db),
    //Tambien es para mi
    "debug" => [
      "pedido_id_generado" => $pedidoId,
      "usuario_id" => $usuarioId,
      "saldo_anterior" => $saldoActual,
      "total_descontado" => $totalCompra,
      "saldo_nuevo" => $nuevoSaldo,
      "items_comprados" => array_values($items)
    ]
  ]);
}

mysqli_close($db);
