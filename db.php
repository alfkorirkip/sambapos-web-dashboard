<?php
$serverName = "SERVER01\SQLEXPRESS"; // Update with your SQL instance
$connectionInfo = array("Database"=>"SambaPOSDB", "UID"=>"sa", "PWD"=>"swt-secret");
$conn = sqlsrv_connect($serverName, $connectionInfo);

if (!$conn) {
    die("Connection failed: " . print_r(sqlsrv_errors(), true));
}
?>