<?php
session_start();
header("Content-Type: application/json; charset=UTF-8");

if (!isset($_SESSION["carrito"])) {
  $_SESSION["carrito"] = [];
}

$input = file_get_contents("php://input");
$datos = json_decode($input, true) ?? [];
$accion = $_GET["accion"] ?? $datos["accion"] ?? "obtener";

switch ($accion) {
  case "agregar":
    $carta = $datos["carta"] ?? null;
    if ($carta && !empty($carta["id"])) {
      $id = $carta["id"];
      $precioFinal = floatval($carta["discountedPrice"] ?? $carta["price"] ?? $carta["basePrice"] ?? 0);

      if (isset($_SESSION["carrito"][$id])) {
        $_SESSION["carrito"][$id]["cantidad"] += 1;
      } else {
        $_SESSION["carrito"][$id] = [
          "id" => $id,
          "name" => $carta["name"],
          "image" => $carta["image"],
          "rarity" => $carta["rarity"] ?? "Common",
          "type" => $carta["type"] ?? "Incoloro",
          "basePrice" => floatval($carta["basePrice"] ?? $precioFinal),
          "price" => $precioFinal,
          "cantidad" => 1,
        ];
      }
    }
    break;

  case "cantidad":
    $id = $datos["id"] ?? "";
    $delta = intval($datos["delta"] ?? 0);
    if (isset($_SESSION["carrito"][$id])) {
      $_SESSION["carrito"][$id]["cantidad"] += $delta;
      if ($_SESSION["carrito"][$id]["cantidad"] <= 0) {
        unset($_SESSION["carrito"][$id]);
      }
    }
    break;

  case "eliminar":
    $id = $datos["id"] ?? "";
    unset($_SESSION["carrito"][$id]);
    break;

  case "vaciar":
    $_SESSION["carrito"] = [];
    break;
}

// Devolvemos siempre el carrito actualizado desde $_SESSION
echo json_encode([
  "status" => "ok",
  "carrito" => array_values($_SESSION["carrito"]),
  //Esto es para mi
  "debug" => [
    "accion_ejecutada" => $accion,
    "json_crudo_recibido" => $input,
    "session_carrito_crudo" => $_SESSION["carrito"],
    "total_tipos_carta" => count($_SESSION["carrito"])
  ]
]);
