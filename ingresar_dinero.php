<?php
session_start();
require_once("conexion.php");

if (!isset($_SESSION["usuario"]["id"])) {
  echo "<script>alert('Debes iniciar sesión para ingresar dinero.'); window.location.href = 'index.php';</script>";
  mysqli_close($db);
  exit();
}

$cantidad = floatval($_POST["cantidad"] ?? 0);

if ($cantidad <= 0 || $cantidad > 100) {
  echo "<script>alert('La cantidad debe estar entre $1.00 y $100.00.'); history.back();</script>";
  mysqli_close($db);
  exit();
}

$usuarioId = intval($_SESSION["usuario"]["id"]);


$stmt = mysqli_prepare($db, "UPDATE usuarios SET saldo = saldo + ? WHERE id = ?");
mysqli_stmt_bind_param($stmt, "di", $cantidad, $usuarioId);
$ok = mysqli_stmt_execute($stmt);
mysqli_stmt_close($stmt);

if ($ok) {

  $_SESSION["usuario"]["saldo"] = floatval($_SESSION["usuario"]["saldo"]) + $cantidad;

  mysqli_close($db);
  echo "<script>
            alert('¡Has ingresado $" . number_format($cantidad, 2) . " exitosamente!');
            window.location.href = 'index.php';
          </script>";
  exit();
} else {
  mysqli_close($db);
  echo "<script>alert('Error al ingresar el dinero en la base de datos.'); history.back();</script>";
  exit();
}
