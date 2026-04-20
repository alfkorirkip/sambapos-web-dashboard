<?php
session_start();

// --- 1. CONFIGURATION ---
$SECRET_PIN = "1234"; // Access PIN

include "db.php";

// --- 2. LOGIN LOGIC ---
if (isset($_POST['pin'])) {
    $inputPin = $_POST['pin'];
    
    // Query to find a user with this PIN
    // Note: We use a parameterized query to prevent SQL Injection
    $userSQL = "SELECT Name, UserRole_Id FROM Users WHERE PinCode = ?";
    $params = array($inputPin);
    $userRes = sqlsrv_query($conn, $userSQL, $params);

    if ($userRes && $userRow = sqlsrv_fetch_array($userRes, SQLSRV_FETCH_ASSOC)) {
        $_SESSION['authenticated'] = true;
        $_SESSION['user_name'] = $userRow['Name'];
        // You can also restrict access to Admins only by checking UserRole_Id
    } else {
        $error = "Access Denied: Invalid PIN";
    }
}


if (isset($_GET['logout'])) {
    session_destroy();
    header("Location: " . $_SERVER['PHP_SELF']);
    exit;
}

// --- 3. AUTHENTICATION BARRIER ---
if (!isset($_SESSION['authenticated'])): ?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <script src="https://cdn.tailwindcss.com"></script>
    <title>SambaPOS Login</title>
</head>
<body class="bg-slate-900 flex items-center justify-center h-screen p-6">
    <div class="bg-white p-8 rounded-3xl shadow-2xl w-full max-w-sm text-center">
        <h2 class="text-2xl font-black text-gray-800 mb-2">Secure Access</h2>
        <p class="text-gray-500 text-sm mb-6">Enter SambaPOS Dashboard PIN</p>
        <form method="POST" class="space-y-4">
            <input type="password" name="pin" pattern="\d*" inputmode="numeric" maxlength="4" placeholder="••••" class="w-full text-center text-3xl tracking-[1em] p-4 border-2 border-gray-100 rounded-xl focus:border-indigo-500 outline-none transition-all">
            <?php if(isset($error)): ?><p class="text-red-500 text-xs font-bold"><?php echo $error; ?></p><?php endif; ?>
            <button type="submit" class="w-full bg-indigo-600 text-white font-bold py-4 rounded-xl shadow-lg hover:bg-indigo-700 active:scale-95 transition-transform">Unlock Dashboard</button>
        </form>
    </div>
</body>
</html>
<?php exit; endif;
// --- SAVE PURCHASE LOGIC ---
if (isset($_POST['save_purchase'])) {
    
    $date = date('Y-m-d H:i:s');
    $user = $_SESSION['user_name'];
    $supplierName = trim($_POST['supplier_name']);

    // Arrays from the dynamic form
    $itemIds = $_POST['item_ids']; // Array
    $qtys    = $_POST['qtys'];     // Array
    $prices  = $_POST['prices'];   // Array
    $units  = $_POST['units'];   // Array

    // 1. Start a SQL Transaction
    sqlsrv_begin_transaction($conn);

    try {
        // --- STEP 1: HANDLE SUPPLIER (Source Warehouse) ---
        // Check if supplier exists
        $checkSupSQL = "SELECT Id FROM Warehouses WHERE Name = ?";
        $supRes = sqlsrv_query($conn, $checkSupSQL, array($supplierName));
        $supRow = sqlsrv_fetch_array($supRes, SQLSRV_FETCH_ASSOC);

        if ($supRow) {
            $sourceWarehouseId = $supRow['Id'];
        } else {
            // Create new Supplier as a Warehouse
            // Note: WarehouseTypeId 1 is usually the 'Warehouse' type
            $createSupSQL = "INSERT INTO Warehouses (Name, WarehouseTypeId, SortOrder) VALUES (?, ?, ?); 
                             SELECT SCOPE_IDENTITY() AS NewID;";
            $createRes = sqlsrv_query($conn, $createSupSQL, array($supplierName, 1, 0)) or die("SQL Error: $createSupSQL : ". print_r(sqlsrv_errors(), true));
            sqlsrv_next_result($createRes);
            $newSupRow = sqlsrv_fetch_array($createRes, SQLSRV_FETCH_ASSOC);
            $sourceWarehouseId = $newSupRow['NewID'];
        }
        // 2. Create the Document Header (This is the "Envelope")
        // Note: InventoryTransactionTypeId '1' is usually the default for "Purchase" 
        $docSQL = "INSERT INTO InventoryTransactionDocuments 
                   (Date, Name) 
                   VALUES (?, ?); SELECT SCOPE_IDENTITY() AS LastID;";
        
        $docParams = array($date, "Web Purchase- $user - $date - $supplierName");
        $docStmt = sqlsrv_query($conn, $docSQL, $docParams) or die("SQL Error: $docSQL : ". print_r(sqlsrv_errors(), true));
        
        if ($docStmt === false) throw new Exception("Doc Insert Failed");
        
        // Fetch the ID of the document we just made
        sqlsrv_next_result($docStmt); 
        $row = sqlsrv_fetch_array($docStmt, SQLSRV_FETCH_ASSOC);
        $docId = $row['LastID'];

        // 3. Insert the actual Inventory Item linked to that Document ID
        // Note: Adjust column names if your version uses InventoryItem_Id vs InventoryItemId
        $itemSQL = "INSERT INTO InventoryTransactions 
                    (InventoryItem_Id, Quantity, TotalPrice, Date, 
                     InventoryTransactionDocumentId, InventoryTransactionTypeId, TargetWarehouseId, SourceWarehouseId, Multiplier, Unit) 
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)";



        foreach ($itemIds as $index => $itemId) {
            $q = $qtys[$index];
            $p = $prices[$index];
            $u = $units[$index];
            $total = $q * $p;
            
            $params = array($itemId, $q, $total, $date, $docId, 1, 1, $sourceWarehouseId, 1, $u);
            $newItemSQL = "INSERT INTO [InventoryTransactions] (
                        [InventoryItem_Id], 
                        [InventoryTransactionDocumentId], 
                        [SourceWarehouseId], 
                        [TargetWarehouseId], 
                        [Quantity], 
                        [Unit], 
                        [Multiplier], 
                        [TotalPrice],
                        InventoryTransactionTypeId,
                        Date
                    )
                    SELECT 
                        Id, 
                        $docId, 
                        $sourceWarehouseId, -- Source is typically 0 for external purchases
                        (SELECT TOP 1 Id FROM [Warehouses] WHERE [Name] = 'Local Warehouse'), -- Target Warehouse
                        $q, -- Quantity to add
                        [BaseUnit], 
                        [TransactionUnitMultiplier], 
                        $total ,-- Purchase Price per unit,
                        1,
                        GETDATE()
                    FROM [InventoryItems] 
                    WHERE [Id] = $itemId;";
            $itemStmt = sqlsrv_query($conn, $newItemSQL);
            if ($itemStmt === false) throw new Exception(print_r(sqlsrv_errors(), true));
        }
        
        // 4. If we got here, commit everything
        sqlsrv_commit($conn);
        $success_msg = "Purchase saved successfully!";
        
    } catch (Exception $e) {
        sqlsrv_rollback($conn);
        $error_msg = "Error: " . $e->getMessage();
    }
}

// Fetch all items for the dropdown
$allItemsSQL = "SELECT Id, Name, BaseUnit FROM InventoryItems ORDER BY Name ASC";
$allItemsRes = sqlsrv_query($conn, $allItemsSQL);
$inventoryList = [];
while($row = sqlsrv_fetch_array($allItemsRes, SQLSRV_FETCH_ASSOC)) { $inventoryList[] = $row; }

$view = isset($_GET['view']) ? $_GET['view'] : 'dashboard';

// --- DATE RANGE LOGIC ---
$startDate = isset($_GET['startDate']) ? $_GET['startDate'] : date('Y-m-01'); // Default: Start of month
$endDate   = isset($_GET['endDate'])   ? $_GET['endDate']   : date('Y-m-d');    // Default: Today

// Sanitize for SQL
$startSQL = $startDate . ' 00:00:00';
$endSQL   = $endDate   . ' 23:59:59';
$dateWhere = " BETWEEN '$startSQL' AND '$endSQL' ";

$selectedDept = isset($_GET['dept']) ? $_GET['dept'] : 'All';
$dateWhere .= ($selectedDept !== 'All') ? " AND DepartmentId = '$selectedDept' " : "";

// --- 4. DATABASE CONNECTION ---

// --- 5. DATA FETCHING ---

// Today's Sales
$salesRes = sqlsrv_query($conn, "SELECT SUM(Price*Quantity) as Total FROM Orders WHERE CreatedDateTime $dateWhere AND CalculatePrice = 1 ");
$totalSales = sqlsrv_fetch_array($salesRes, SQLSRV_FETCH_ASSOC)['Total'] ?? 0;

// Monthly Comparison Logic
$thisMonthSQL = "SELECT SUM(TotalAmount) as Total FROM Tickets WHERE Date >= DATEADD(month, DATEDIFF(month, 0, GETDATE()), 0)";
$thisMonthRes = sqlsrv_query($conn, $thisMonthSQL);
$thisMonthSales = sqlsrv_fetch_array($thisMonthRes, SQLSRV_FETCH_ASSOC)['Total'] ?? 0;

$lastMonthSQL = "SELECT SUM(TotalAmount) as Total FROM Tickets WHERE Date >= DATEADD(month, DATEDIFF(month, 0, GETDATE()) - 1, 0) AND Date < DATEADD(month, DATEDIFF(month, 0, GETDATE()), 0)";
$lastMonthRes = sqlsrv_query($conn, $lastMonthSQL);
$lastMonthSales = sqlsrv_fetch_array($lastMonthRes, SQLSRV_FETCH_ASSOC)['Total'] ?? 0;
$growth = ($lastMonthSales > 0) ? (($thisMonthSales - $lastMonthSales) / $lastMonthSales) * 100 : 0;

// Itemized Profit & COGS
$avgInventoryCostSQL = "
    SELECT InventoryItem_Id, 
           SUM(TotalPrice) / NULLIF(SUM(Quantity), 0) as AvgCost
    FROM InventoryTransactions 
    WHERE TotalPrice > 0 
    GROUP BY InventoryItem_Id";

$recipeCogsQuery = "
    WITH IngredientCosts AS (
        SELECT 
            P.Name,
            P.MenuItemId,
            SUM(RI.Quantity * AC.AvgCost) as TotalRecipeCost
        FROM Recipes R
        JOIN MenuItemPortions P ON R.Portion_Id = P.Id
        JOIN RecipeItems RI ON R.Id = RI.RecipeId
        LEFT JOIN ($avgInventoryCostSQL) AC ON RI.InventoryItem_Id = AC.InventoryItem_Id
        GROUP BY P.Name, P.MenuItemId
    )
    SELECT 
        O.MenuItemName,
        SUM(O.Quantity) as QtySold,
        SUM(O.Price * O.Quantity) as TotalRevenue,
        SUM(O.Quantity * ISNULL(IC.TotalRecipeCost, 0)) as TotalCOGS
    FROM Orders O
    LEFT JOIN IngredientCosts IC ON O.MenuItemId = IC.MenuItemId
    WHERE O.CreatedDateTime $dateWhere
    AND O.CalculatePrice = 1  -- This removes Voids and Gifts
    GROUP BY O.MenuItemName
    ORDER BY O.MenuItemName ASC";

$cogsRes = sqlsrv_query($conn, $recipeCogsQuery) or die("SQL Error: $recipeCogsQuery : ". print_r(sqlsrv_errors(), true));

$grandRev = 0;
$grandCOGS = 0;
$reportData = [];

while($r = sqlsrv_fetch_array($cogsRes, SQLSRV_FETCH_ASSOC)) {
    $r['Profit'] = $r['TotalRevenue'] - $r['TotalCOGS'];
    $r['Margin'] = ($r['TotalRevenue'] > 0) ? ($r['Profit'] / $r['TotalRevenue']) * 100 : 0;
    
    $grandRev += $r['TotalRevenue'];
    $grandCOGS += $r['TotalCOGS'];
    $reportData[] = $r;
}
$grandProfit = $grandRev - $grandCOGS;
$overallMargin = ($grandRev > 0) ? ($grandProfit / $grandRev) * 100 : 0;

// Waste Tracking
$wasteRes = sqlsrv_query($conn, "SELECT SUM(IT.Quantity * AC.AvgCost) as Val FROM InventoryTransactions IT LEFT JOIN (SELECT InventoryItem_Id, SUM(TotalPrice)/NULLIF(SUM(Quantity),0) as AvgCost FROM InventoryTransactions GROUP BY InventoryItem_Id) AC ON IT.InventoryItem_Id = AC.InventoryItem_Id WHERE IT.Date >= CAST(GETDATE() AS DATE) AND IT.TotalPrice = 0");
$totalWaste = sqlsrv_fetch_array($wasteRes, SQLSRV_FETCH_ASSOC)['Val'] ?? 0;

// 7-Day Trend (Chart.js)
$trendRes = sqlsrv_query($conn, "SELECT CAST(Date AS DATE) as d, SUM(TotalAmount) as t FROM Tickets WHERE Date >= DATEADD(day, -7, GETDATE()) GROUP BY CAST(Date AS DATE) ORDER BY d ASC");
$tDates = []; $tTotals = [];
while($tr = sqlsrv_fetch_array($trendRes, SQLSRV_FETCH_ASSOC)) { $tDates[] = $tr['d']->format('M d'); $tTotals[] = (float)$tr['t']; }

// Low Stock Alerts (< 10 units)
$stockRes = sqlsrv_query($conn, "SELECT II.Name, SUM(IT.Quantity) as Qty FROM InventoryItems II LEFT JOIN InventoryTransactions IT ON II.Id = IT.InventoryItem_Id GROUP BY II.Name HAVING SUM(IT.Quantity) < 10 ORDER BY Qty ASC");

$voidsQuery = "
    WITH IngredientCosts AS (
        SELECT 
            P.MenuItemId, P.Name, P.Id as PortionId,
            SUM(RI.Quantity * AC.AvgCost) as TotalRecipeCost
        FROM Recipes R
        JOIN MenuItemPortions P ON R.Portion_id = P.Id
        JOIN RecipeItems RI ON R.Id = RI.RecipeId
        LEFT JOIN ($avgInventoryCostSQL) AC ON RI.InventoryItem_Id = AC.InventoryItem_Id
        GROUP BY P.MenuItemId, P.Name, P.Id
    )
    SELECT 
        O.MenuItemName,
        O.PortionName,
        O.CreatedDateTime,
        O.CreatingUserName AS UserName, -- Tracks which staff member performed the void
        SUM(O.Quantity) as VoidQty,
        SUM(O.Price * O.Quantity) as LostRevenue,
        SUM(O.Quantity * ISNULL(IC.TotalRecipeCost, 0)) as LostInventoryValue
    FROM Orders O
    LEFT JOIN IngredientCosts IC ON O.MenuItemId = IC.MenuItemId
    WHERE O.CreatedDateTime $dateWhere
      AND O.CalculatePrice = 0 -- Specifically target Voids/Gifts
    GROUP BY O.MenuItemName, O.PortionName, O.CreatingUserName,  O.CreatedDateTime
    ORDER BY LostRevenue DESC";

$voidsRes = sqlsrv_query($conn, $voidsQuery) or die("SQL Error: $voidsQuery : ". print_r(sqlsrv_errors(), true));
$totalLostRev = 0;
$totalLostInv = 0;
$voidData = [];

while($v = sqlsrv_fetch_array($voidsRes, SQLSRV_FETCH_ASSOC)) {
    $totalLostRev += $v['LostRevenue'];
    $totalLostInv += $v['LostInventoryValue'];
    $voidData[] = $v;
}

$deptSQL = "SELECT Id, Name FROM Departments ";
$deptRes = sqlsrv_query($conn, $deptSQL);
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>SambaPOS Insight</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <style>@media print { .no-print { display: none !important; } }</style>
</head>
<body class="bg-gray-50 pb-12">

    <header class="bg-indigo-700 text-white p-4 sticky top-0 z-50 shadow-lg">
        <div class="max-w-7xl mx-auto flex justify-between items-center">
            <h1 class="font-black tracking-tighter text-xl italic">SAMBAPOS BI</h1>
            
            <div class="hidden md:flex space-x-2 text-[10px] font-bold uppercase">
                <a href="?view=dashboard" class="px-4 py-2 rounded-full <?= $view=='dashboard'?'bg-indigo-900':'text-indigo-200 hover:bg-indigo-600' ?>">Dashboard</a>
                <a href="?view=purchases" class="px-4 py-2 rounded-full <?= $view=='purchases'?'bg-indigo-900':'text-indigo-200 hover:bg-indigo-600' ?>">Purchases</a>
                <a href="?view=orders" class="px-4 py-2 rounded-full <?= $view=='orders'?'bg-indigo-900':'text-indigo-200 hover:bg-indigo-600' ?>">Orders</a>
                <a href="?logout=1" class="px-4 py-2 rounded-full text-red-200 hover:bg-red-600">Logout</a>
            </div>

            <div class="flex items-center space-x-2">
                <div class="bg-indigo-500 px-3 py-1 rounded-lg">
                    <span class="text-[10px] font-bold uppercase"><?= $_SESSION['user_name'] ?></span>
                </div>
            </div>
        </div>
    </header>

    <nav class="md:hidden fixed bottom-0 left-0 right-0 bg-white border-t border-gray-200 z-50 px-6 py-3 shadow-[0_-5px_20px_rgba(0,0,0,0.05)]">
        <div class="flex justify-around items-center">
            <a href="?view=dashboard" class="flex flex-col items-center space-y-1 <?= $view=='dashboard'?'text-indigo-600':'text-gray-400' ?>">
                <svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 6a2 2 0 012-2h2a2 2 0 012 2v2a2 2 0 01-2 2H6a2 2 0 01-2-2V6zM14 6a2 2 0 012-2h2a2 2 0 012 2v2a2 2 0 01-2 2h-2a2 2 0 01-2-2V6zM4 16a2 2 0 012-2h2a2 2 0 012 2v2a2 2 0 01-2 2H6a2 2 0 01-2-2v-2zM14 16a2 2 0 012-2h2a2 2 0 012 2v2a2 2 0 01-2 2h-2a2 2 0 01-2-2v-2z"></path></svg>
                <span class="text-[10px] font-bold uppercase">Home</span>
            </a>
            
            <a href="?view=purchases" class="flex flex-col items-center space-y-1 <?= $view=='purchases'?'text-indigo-600':'text-gray-400' ?>">
                <svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v3m0 0v3m0-3h3m-3 0H9m12 0a9 9 0 11-18 0 9 9 0 0118 0z"></path></svg>
                <span class="text-[10px] font-bold uppercase">Add Stock</span>
            </a>

            <a href="?view=orders" class="flex flex-col items-center space-y-1 <?= $view=='orders'?'text-indigo-600':'text-gray-400' ?>">
                    <svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5H7a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2V7a2 2 0 00-2-2h-2M9 5a2 2 0 002 2h2a2 2 0 002-2M9 5a2 2 0 012-2h2a2 2 0 012 2m-3 7h3m-3 4h3m-6-4h.01M9 16h.01"></path>
                    </svg>
                    <span class="text-[10px] font-bold uppercase">Orders</span>
            </a>

            <a href="?logout=1" class="flex flex-col items-center space-y-1 text-red-400">
                <svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17 16l4-4m0 0l-4-4m4 4H7m6 4v1a3 3 0 01-3 3H6a3 3 0 01-3-3V7a3 3 0 013-3h4a3 3 0 013 3v1"></path></svg>
                <span class="text-[10px] font-bold uppercase">Exit</span>
            </a>
        </div>
    </nav>

    <main class="max-w-7xl mx-auto p-4 space-y-6">

        <?php if ($view == 'purchases'): include 'purchases.php'; ?>
            
    <?php elseif ($view == 'create_purchase'): include 'create_purchase.php'; ?>
        
    <?php elseif ($view == 'orders'): include 'orders.php'; ?>
        
    <?php else : ?>

        <div class="max-w-7xl mx-auto px-4 mt-4 no-print">
            <div class="bg-white p-6 rounded-3xl shadow-sm border border-indigo-50">
                <form method="GET" action="" class="flex flex-col lg:flex-row lg:items-end gap-4">
                    
                    <div class="flex-1">
                        <label class="text-[10px] font-bold text-gray-400 uppercase ml-2">From</label>
                        <input type="date" name="startDate" value="<?php echo $startDate; ?>" 
                            class="w-full mt-1 p-3 bg-gray-50 border-none rounded-2xl font-bold text-gray-800 focus:ring-2 focus:ring-indigo-500">
                    </div>

                    <div class="flex-1">
                        <label class="text-[10px] font-bold text-gray-400 uppercase ml-2">To</label>
                        <input type="date" name="endDate" value="<?php echo $endDate; ?>" 
                            class="w-full mt-1 p-3 bg-gray-50 border-none rounded-2xl font-bold text-gray-800 focus:ring-2 focus:ring-indigo-500">
                    </div>

                    <div class="flex gap-2">
                        <button type="submit" class="flex-1 lg:flex-none bg-indigo-600 text-white px-8 py-3 rounded-2xl font-bold shadow-lg shadow-indigo-200 hover:bg-indigo-700 transition-all">
                            Filter
                        </button>
                        
                        <a href="?startDate=<?php echo date('Y-m-d'); ?>&endDate=<?php echo date('Y-m-d'); ?>" 
                        class="p-3 bg-gray-100 text-gray-500 rounded-2xl hover:bg-gray-200">
                            <svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 4v5h.582m15.356 2A8.001 8.001 0 004.582 9m0 0H9m11 11v-5h-.581m0 0a8.003 8.003 0 01-15.357-2m15.357 2H15"></path></svg>
                        </a>
                    </div>
                </form>

                <div class="flex flex-wrap gap-2 mt-4 border-t pt-4 border-gray-50">
                    <a href="?startDate=<?php echo date('Y-m-d', strtotime('monday this week')); ?>&endDate=<?php echo date('Y-m-d'); ?>" class="text-[10px] font-bold text-indigo-600 bg-indigo-50 px-3 py-1 rounded-full uppercase">This Week</a>
                    <a href="?startDate=<?php echo date('Y-m-01'); ?>&endDate=<?php echo date('Y-m-d'); ?>" class="text-[10px] font-bold text-indigo-600 bg-indigo-50 px-3 py-1 rounded-full uppercase">This Month</a>
                    <a href="?startDate=<?php echo date('Y-m-d', strtotime('-7 days')); ?>&endDate=<?php echo date('Y-m-d'); ?>" class="text-[10px] font-bold text-indigo-600 bg-indigo-50 px-3 py-1 rounded-full uppercase">Last 7 Days</a>
                    <a href="?startDate=<?php echo date('Y-m-d'); ?>&endDate=<?php echo date('Y-m-d'); ?>" class="text-[10px] font-bold text-indigo-600 bg-indigo-50 px-3 py-1 rounded-full uppercase">Today</a>
                    <a href="?startDate=<?php echo date('Y-m-d', strtotime('-1 days')); ?>&endDate=<?php echo date('Y-m-d', strtotime('-1 days')); ?>" class="text-[10px] font-bold text-indigo-600 bg-indigo-50 px-3 py-1 rounded-full uppercase">Yesterday</a>
                    <a href="?startDate=<?php echo date('Y-m-01', strtotime('-1 month')); ?>&endDate=<?php echo date('Y-m-31', strtotime('-1 month')); ?>" class="text-[10px] font-bold text-indigo-600 bg-indigo-50 px-3 py-1 rounded-full uppercase">Last Month</a>
                </div>
            </div>
        </div>

        <div class="grid grid-cols-1 md:grid-cols-3 gap-4">
            <div class="bg-white p-6 rounded-3xl shadow-sm border-b-4 border-indigo-500">
                <p class="text-[10px] font-bold text-gray-400 uppercase">Revenue</p>
                <h2 class="text-3xl font-black text-slate-800"><?php echo number_format($totalSales, 2); ?></h2>
            </div>
            <div class="bg-white p-6 rounded-3xl shadow-sm border-b-4 border-red-500">
                <p class="text-[10px] font-bold text-gray-400 uppercase">COGS</p>
                <h2 class="text-3xl font-black text-red-500"><?php echo number_format($grandCOGS, 2); ?></h2>
            </div>
            <div class="bg-white p-6 rounded-3xl shadow-sm border-b-4 border-emerald-500">
                <p class="text-[10px] font-bold text-gray-400 uppercase">Net Income</p>
                <h2 class="text-3xl font-black text-emerald-600"><?php echo number_format($totalSales - $grandCOGS - $totalWaste, 2); ?></h2>
            </div>
        </div>

        <div class="bg-white p-6 rounded-3xl shadow-sm border border-gray-100 flex items-center justify-between">
            <div>
                <p class="text-[10px] font-bold text-gray-400 uppercase">This Month vs Last</p>
                <h3 class="text-xl font-bold"><?php echo number_format($thisMonthSales, 2); ?></h3>
            </div>
            <div class="text-right">
                <span class="px-3 py-1 rounded-full text-xs font-bold <?php echo $growth >= 0 ? 'bg-emerald-100 text-emerald-700' : 'bg-red-100 text-red-700'; ?>">
                    <?php echo $growth >= 0 ? '↑' : '↓'; ?> <?php echo abs(round($growth, 1)); ?>%
                </span>
            </div>
        </div>

        <div class="bg-white rounded-3xl shadow-sm border border-gray-200 overflow-hidden">
            <div class="p-5 bg-gray-50 border-b flex justify-between items-center">
                <h3 class="font-bold text-slate-700 text-xs uppercase">Itemized Profit Analysis</h3>
                <button onclick="window.print()" class="no-print bg-slate-800 text-white px-4 py-1.5 rounded-full text-[10px] font-bold">PRINT REPORT</button>
            </div>
            <div class="overflow-x-auto">
                <table class="w-full text-left text-sm">
                    <thead>
                        <tr class="bg-gray-100 text-gray-500 text-[10px] font-bold uppercase">
                            <th class="p-4">Menu Item</th>
                            <th class="p-4 text-center">Qty</th>
                            <th class="p-4 text-center">Sales</th>
                            <th class="p-4 text-right">Cost</th>
                            <th class="p-4 text-right">Net Profit</th>
                            <th class="p-4 text-right">Margin %</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-100">
                        <?php foreach($reportData as $d): ?>
                        <tr class="hover:bg-indigo-50/50 transition-colors">
                            <td class="p-4 font-bold text-slate-700"><?php echo $d['MenuItemName']; ?></td>
                            <td class="p-4 text-center"><?php echo (int)$d['QtySold']; ?></td>
                            <td class="p-4 text-right text-gray-400 font-mono text-xs">
                                <?php echo number_format($d['TotalRevenue'], 2); ?>
                            </td>
                            <td class="p-4 text-right text-gray-400 font-mono text-xs">
                                <?php echo number_format($d['TotalCOGS'], 2); ?>
                            </td>
                            <td class="p-4 text-right font-black text-indigo-600">
                                <?php echo number_format($d['Profit'], 2); ?>
                            </td>
                            <td class="p-4 text-right">
                                <span class="inline-block px-2 py-0.5 rounded text-[10px] font-black <?php echo ($d['Margin'] < 35) ? 'bg-red-100 text-red-600' : 'bg-emerald-100 text-emerald-600'; ?>">
                                    <?php echo round($d['Margin']); ?>%
                                </span>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                    <tfoot class="bg-slate-900 text-white font-bold sticky bottom-0 z-10">
                        <tr>
                            <td colspan="2" class="p-4 text-xs uppercase">TOTAL</td>
                            
                            <td class="p-4 text-right text-emerald-400"><?php echo number_format($grandRev, 2); ?></td>
                            <td class="p-4 text-right text-red-300"><?php echo number_format($grandCOGS, 2); ?></td>
                            <td class="p-4 text-right text-red-300"><?php echo number_format($grandProfit, 2); ?></td>
                            <td class="p-4 text-right">
                                <span class="text-xs <?php echo ($overallMargin < 30) ? 'text-red-400' : 'text-emerald-400'; ?>">
                                    <?php echo round($overallMargin); ?>%
                                </span>
                            </td>
                        </tr>
                    </tfoot>
                </table>
            </div>
        </div>

        <div class="bg-white p-6 rounded-3xl shadow-sm border border-gray-100 no-print">
            <h3 class="text-xs font-bold text-gray-400 uppercase mb-4">7-Day Performance</h3>
            <div class="h-64"><canvas id="salesChart"></canvas></div>
        </div>

        <div class="bg-amber-50 rounded-3xl border border-amber-200 overflow-hidden">
            <div class="p-4 bg-amber-100 font-bold text-amber-800 text-[10px] flex justify-between">
                <span>LOW STOCK ALERTS</span>
                <span class="animate-pulse">CRITICAL</span>
            </div>
            <div class="p-4 grid grid-cols-2 md:grid-cols-4 gap-4">
                <?php while($s = sqlsrv_fetch_array($stockRes, SQLSRV_FETCH_ASSOC)): ?>
                <div class="bg-white p-3 rounded-xl shadow-sm border border-amber-200">
                    <p class="text-xs text-gray-500 truncate"><?php echo $s['Name']; ?></p>
                    <p class="text-lg font-black text-amber-700"><?php echo number_format($s['Qty'], 1); ?></p>
                </div>
                <?php endwhile; ?>
            </div>
        </div>

        <!-- Inventory Report -->
        <?php
        // --- INVENTORY REPORT LOGIC ---

        // 1. Get Consumption based on Sales + Recipes for the selected range
        $consumptionSQL = "
            SELECT 
                RI.InventoryItem_Id,
                SUM(O.Quantity * RI.Quantity) as TotalConsumed
            FROM Orders O
            JOIN Recipes R ON O.PortionName = (SELECT Name FROM MenuItemPortions WHERE MenuItemId = O.MenuItemId AND Id = R.Portion_Id) AND MenuItemId = (SELECT MenuItemId FROM MenuItemPortions WHERE MenuItemId = O.MenuItemId AND Id = R.Portion_Id)
            JOIN RecipeItems RI ON R.Id = RI.RecipeId
            WHERE O.CreatedDateTime >= '$startSQL' AND O.CreatedDateTime <= '$endSQL'
              AND O.CalculatePrice = 1
            GROUP BY RI.InventoryItem_Id";

        // 2. Get Purchases (Transactions with Price > 0)
        $purchasesSQL = "
            SELECT InventoryItem_Id, SUM(Quantity) as TotalPurchased
            FROM InventoryTransactions 
            WHERE TotalPrice > 0
            GROUP BY InventoryItem_Id";

        // 3. Get Waste (Transactions with Price = 0)
        $wasteInvSQL = "
            SELECT InventoryItem_Id, SUM(Quantity) as TotalWasted
            FROM InventoryTransactions 
            WHERE TotalPrice = 0
            GROUP BY InventoryItem_Id";

        // 4. Combine everything for the Inventory Master List
        $inventorySQL = "
            SELECT 
                II.Name,
                II.BaseUnit,
                ISNULL(P.TotalPurchased, 0) as Purchased,
                ISNULL(W.TotalWasted, 0) as Wasted,
                ISNULL(C.TotalConsumed, 0) as Consumed,
                (SELECT SUM(Quantity) FROM InventoryTransactions WHERE InventoryItem_Id = II.Id) as CurrentStock
            FROM InventoryItems II
            LEFT JOIN ($purchasesSQL) P ON II.Id = P.InventoryItem_Id
            LEFT JOIN ($wasteInvSQL) W ON II.Id = W.InventoryItem_Id
            LEFT JOIN ($consumptionSQL) C ON II.Id = C.InventoryItem_Id
            ORDER BY II.Name ASC";

        $invRes = sqlsrv_query($conn, $inventorySQL) or die("SQL Error: $inventorySQL : ". print_r(sqlsrv_errors(), true));
        $inventoryData = [];
        while($iRow = sqlsrv_fetch_array($invRes, SQLSRV_FETCH_ASSOC)) {
            $inventoryData[] = $iRow;
        }
        ?>

        <div class="max-w-7xl mx-auto px-4 mt-8">
            <div class="bg-white rounded-3xl shadow-sm border border-gray-200 p-6 overflow-hidden">
                <div class="mb-6 flex justify-between items-center">
                    <h3 class="font-bold text-slate-800 text-sm uppercase tracking-widest">Inventory Intelligence</h3>
                </div>
                
                <table id="inventoryTable" class="display w-full text-sm">
                    <thead>
                        <tr class="text-slate-400 text-[10px] font-bold uppercase">
                            <th>Item Name</th>
                            <th>Base Unit</th>
                            <th class="text-center">Purchased</th>
                            <th class="text-center">Wasted</th>
                            <th class="text-center">Sold</th>
                            <th class="text-right">Closing Stock</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100">
                        <?php foreach($inventoryData as $inv): ?>
                        <tr class="hover:bg-slate-50">
                            <td class="font-bold text-slate-700"><?= $inv['Name'] ?></td>
                            <td class="text-xs text-slate-400 uppercase"><?= $inv['BaseUnit'] ?></td>
                            <td class="text-center font-medium"><?= number_format($inv['Purchased'], 2) ?></td>
                            <td class="text-center text-orange-600"><?= number_format($inv['Wasted'], 2) ?></td>
                            <td class="text-center text-blue-600 font-semibold"><?= number_format($inv['Consumed'], 2) ?></td>
                            <td class="text-right">
                                <span class="px-3 py-1 rounded-full text-xs font-black <?= ($inv['CurrentStock'] < 5) ? 'bg-red-100 text-red-600' : 'bg-slate-100 text-slate-700' ?>">
                                    <?= $inv['CurrentStock']-$inv['Consumed']; ?>
                                </span>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>

        <div class="max-w-7xl mx-auto px-4 mt-8 no-print">
            <div class="bg-red-50 rounded-3xl border border-red-200 overflow-hidden shadow-sm">
                <div class="p-5 bg-red-100 flex justify-between items-center">
                    <h3 class="font-black text-red-800 text-xs uppercase tracking-tighter">Loss Prevention: Void Analytics</h3>
                    <span class="bg-red-600 text-white text-[10px] px-2 py-0.5 rounded-full font-bold">CRITICAL</span>
                </div>
                
                <div class="p-6 grid grid-cols-1 md:grid-cols-2 gap-6 border-b border-red-100">
                    <div>
                        <p class="text-[10px] font-bold text-red-400 uppercase">Total Revenue Lost</p>
                        <h2 class="text-3xl font-black text-red-700"><?php echo number_format($totalLostRev, 2); ?></h2>
                    </div>
                    <div>
                        <p class="text-[10px] font-bold text-red-400 uppercase">Inventory Potentially Wasted</p>
                        <h2 class="text-3xl font-black text-red-700"><?php echo number_format($totalLostInv, 2); ?></h2>
                    </div>
                </div>

                <div class="overflow-x-auto">
                    <table class="w-full text-left text-sm">
                        <thead class="bg-red-50 text-red-400 text-[10px] font-bold uppercase">
                            <tr>
                                <th class="p-4">Staff Member</th>
                                <th class="p-4">Item (Portion)</th>
                                <th class="p-4 text-center">Qty</th>
                                <th class="p-4">Time</th>
                                <th class="p-4 text-right">Potential Revenue</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-red-100">
                            <?php if(empty($voidData)): ?>
                                <tr><td colspan="4" class="p-8 text-center text-red-300 italic">No voids recorded today. Great job!</td></tr>
                            <?php endif; ?>
                            <?php foreach($voidData as $v): ?>
                            <tr class="hover:bg-red-100/30 transition-colors">
                                <td class="p-4 font-bold text-red-900"><?php echo $v['UserName']; ?></td>
                                <td class="p-4 text-red-700 text-xs">
                                    <?php echo $v['MenuItemName']; ?> (<?php echo $v['PortionName']; ?>)
                                </td>
                                <td class="p-4 text-center font-bold text-red-800"><?php echo (int)$v['VoidQty']; ?></td>
                                <td class="p-4 font-bold text-red-900"><?php echo $v['CreatedDateTime']->format('d/m/Y g:i a'); ?></td>
                                <td class="p-4 text-right font-black text-red-600"><?php echo number_format($v['LostRevenue'], 2); ?></td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
        <?php endif; ?>
    </main>

    <script src="https://cdn.jsdelivr.net/npm/chart.js"></script>
    <script>
        const ctx = document.getElementById('salesChart').getContext('2d');
        new Chart(ctx, {
            type: 'line',
            data: {
                labels: <?php echo json_encode($tDates); ?>,
                datasets: [{
                    label: 'Revenue',
                    data: <?php echo json_encode($tTotals); ?>,
                    borderColor: '#4338ca',
                    backgroundColor: 'rgba(67, 56, 202, 0.05)',
                    fill: true,
                    tension: 0.4,
                    borderWidth: 4,
                    pointRadius: 0
                }]
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                plugins: { legend: { display: false } },
                scales: { x: { grid: { display: false } }, y: { beginAtZero: true, grid: { color: '#f1f5f9' } } }
            }
        });
    </script>
    
    <link rel="stylesheet" href="https://cdn.datatables.net/1.13.6/css/jquery.dataTables.min.css">
    <link rel="stylesheet" href="https://cdn.datatables.net/buttons/2.4.1/css/buttons.dataTables.min.css">
    <link rel="stylesheet" href="https://cdn.datatables.net/responsive/2.5.0/css/responsive.dataTables.min.css">

    <script src="https://code.jquery.com/jquery-3.7.0.min.js"></script>
    <script src="https://cdn.datatables.net/1.13.6/js/jquery.dataTables.min.js"></script>

    <script src="https://cdn.datatables.net/buttons/2.4.1/js/dataTables.buttons.min.js"></script>
    <script src="https://cdnjs.cloudflare.com/ajax/libs/jszip/3.10.1/jszip.min.js"></script>
    <script src="https://cdnjs.cloudflare.com/ajax/libs/pdfmake/0.1.53/pdfmake.min.js"></script>
    <script src="https://cdnjs.cloudflare.com/ajax/libs/pdfmake/0.1.53/vfs_fonts.js"></script>
    <script src="https://cdn.datatables.net/buttons/2.4.1/js/buttons.html5.min.js"></script>
    <script src="https://cdn.datatables.net/buttons/2.4.1/js/buttons.print.min.js"></script>
    <script src="https://cdn.datatables.net/responsive/2.5.0/js/dataTables.responsive.min.js"></script>

    <style>
        #k2_phone {
            color: #0f172a !important; /* Forces slate-900 */
            -moz-appearance: textfield; /* Removes arrow spinners for cleaner look */
        }

        /* Removes arrow spinners in Chrome/Safari */
        #k2_phone::-webkit-outer-spin-button,
        #k2_phone::-webkit-inner-spin-button {
            -webkit-appearance: none;
            margin: 0;
        }
        /* Styling buttons to match the dashboard */
        .dt-buttons { margin-bottom: 16px; }
        button.dt-button {
            background: #4f46e5 !important; /* Indigo-600 */
            color: white !important;
            border-radius: 10px !important;
            border: none !important;
            font-size: 10px !important;
            font-weight: bold !important;
            text-transform: uppercase !important;
            padding: 8px 16px !important;
            transition: all 0.2s !important;
        }
        button.dt-button:hover { background: #4338ca !important; transform: translateY(-1px); }
    </style>

    <link href="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/css/select2.min.css" rel="stylesheet" />
    <script src="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/js/select2.min.js"></script>

    <style>
        /* Styling Select2 to match your Tailwind theme */
        .select2-container--default .select2-selection--single {
            border-radius: 0.75rem !important;
            border: 2px solid #f3f4f6 !important;
            height: 48px !important;
            padding: 10px !important;
            background-color: #f9fafb !important;
        }
        .select2-container--default .select2-selection--single .select2-selection__arrow {
            height: 46px !important;
        }
        .select2-dropdown {
            border-radius: 1rem !important;
            border: 1px solid #e5e7eb !important;
            box-shadow: 0 10px 15px -3px rgba(0, 0, 0, 0.1) !important;
        }
    </style>

    <script>
    $(document).ready(function() {
        $('#inventoryTable').DataTable({
            "pageLength": 50,
            "dom": '<"flex flex-col md:flex-row justify-between items-center mb-4"Bf>rt<"flex justify-between items-center mt-4"ip>l',
            "buttons": [
                {
                    extend: 'excelHtml5',
                    text: 'Export Excel',
                    title: 'SambaPOS_Inventory_<?= $startDate ?>_to_<?= $endDate ?>',
                    className: 'shadow-sm'
                },
                {
                    extend: 'pdfHtml5',
                    text: 'PDF Report',
                    orientation: 'portrait',
                    pageSize: 'A4',
                    title: 'Inventory Movement: <?= $startDate ?> to <?= $endDate ?>'
                },
                {
                    extend: 'print',
                    text: 'Print Table'
                }
            ],
            "language": {
                "search": "",
                "searchPlaceholder": "Filter items..."
            },
            "responsive": true,
            "order": [[ 0, "asc" ]] // Sort by Closing Stock lowest first
        });

        initSearchableSelects();
    
        // Important: Re-init after OCR upload finishes
        <?php if (!empty($scannedItems)): ?>
            initSearchableSelects();
        <?php endif; ?>
    });
    </script>

    <script>
        function addRow() {
            const tbody = document.getElementById('purchaseBody');
            const firstRow = tbody.querySelector('.item-row');
            const newRow = firstRow.cloneNode(true);
            
            // Clear inputs in the new row
            newRow.querySelectorAll('input').forEach(input => input.value = '');
            newRow.querySelector('select').selectedIndex = 0;
            
            tbody.appendChild(newRow);
        }

        function removeRow(btn) {
            const rows = document.querySelectorAll('.item-row');
            if (rows.length > 1) {
                btn.closest('tr').remove();
            }
        }
    </script>

    <?php
    // Prepare a JS-friendly mapping of Item IDs to Base Units
    $unitMapping = [];
    foreach ($inventoryList as $item) {
        $unitMapping[$item['Id']] = $item['BaseUnit'];
    }
    ?>

    <script>
    function calculateTotals() {
        let grandTotal = 0;
        const rows = document.querySelectorAll('.item-row');

        rows.forEach(row => {
            const qty = parseFloat(row.querySelector('.qty-input').value) || 0;
            const price = parseFloat(row.querySelector('.price-input').value) || 0;
            const lineTotal = qty * price;
            
            row.querySelector('.line-total').textContent = lineTotal.toFixed(2);
            
            if(lineTotal > 0) {
                row.querySelector('.line-total').classList.remove('text-slate-400');
                row.querySelector('.line-total').classList.add('text-slate-900', 'font-bold');
            }
            
            grandTotal += lineTotal;
        });

        document.getElementById('grandTotal').textContent = grandTotal.toFixed(2);
    }

    // Event delegation to catch changes in any input
    document.getElementById('purchaseBody').addEventListener('input', function(e) {
        if (e.target.classList.contains('qty-input') || e.target.classList.contains('price-input')) {
            calculateTotals();
        }
    });

    // Function to initialize Search on all item-select dropdowns
    function initSearchableSelects() {
        $('.item-select').each(function() {
            if (!$(this).hasClass("select2-hidden-accessible")) {
                $(this).select2({
                    placeholder: "Search for an item...",
                    width: '100%',
                    dropdownParent: $(this).parent()
                });
            }
        });
    }

    function addRow() {
        const tbody = document.getElementById('purchaseBody');
        const rows = tbody.querySelectorAll('.item-row');
        const lastRow = rows[rows.length - 1];

        // Destroy Select2 on the row we are about to clone to avoid ID conflicts
        $(lastRow).find('.item-select').select2('destroy');
        
        const newRow = lastRow.cloneNode(true);
        
        // Reset values in new row
        newRow.querySelectorAll('input').forEach(input => input.value = '');
        newRow.querySelector('.line-total').textContent = '0.00';
        newRow.querySelector('.line-total').classList.add('text-slate-400');
        newRow.querySelector('.line-total').classList.remove('text-slate-900', 'font-bold');
        newRow.querySelector('select').selectedIndex = 0;
        
        tbody.appendChild(newRow);

        // Re-initialize Search on both the old and the new row
        initSearchableSelects();
        calculateTotals();
    }

    function removeRow(btn) {
        const rows = document.querySelectorAll('.item-row');
        if (rows.length > 1) {
            btn.closest('tr').remove();
            calculateTotals();
        } else {
            alert("Invoice must have at least one item.");
        }
    }

    // Inject the mapping into JavaScript
    const itemUnits = <?= json_encode($unitMapping) ?>;

    function updateRowUnit(selectElement) {
        const row = selectElement.closest('.item-row');
        console.log(row);
        const badge = row.querySelector('.unit-badge');
        const itemId = selectElement.value;

        if (itemId && itemUnits[itemId]) {
            badge.value = itemUnits[itemId];
        } 
    }

    </script>

</body>
</html>