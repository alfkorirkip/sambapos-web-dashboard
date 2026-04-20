<?php
$serverName = "FIDHO\SQLEXPRESS"; // Update with your SQL instance
$connectionInfo = array("Database"=>"JafraPOSDB", "UID"=>"sa", "PWD"=>"Alf@2019");
// $connectionInfo = array("Database"=>"starwood_pos", "UID"=>"sa", "PWD"=>"Wooden");
$conn = sqlsrv_connect($serverName, $connectionInfo);

if (!$conn) {
    die("Connection failed: " . print_r(sqlsrv_errors(), true));
}
?>

<?php
// $serverName = "JAFRAPOS"; // Update with your SQL instance
// $connectionInfo = array("Database"=>"JafraPOSDB", "UID"=>"sa", "PWD"=>"elephant", "TrustServerCertificate" => true,"Driver" => "{ODBC Driver 18 for SQL Server}");
// $conn = sqlsrv_connect($serverName, $connectionInfo);
// //$conn = odbc_connect("Driver={ODBC Driver 17 for SQL Server};Server=$serverName;Database=JafraPOSDB;",  "sa", "elephant");
// if (!$conn) {
//     die("Connection failed: " . print_r(sqlsrv_errors(), true));
// }
?>