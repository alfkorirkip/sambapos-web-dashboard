<?php
            // 1. Fetch Purchases for the selected date range
            $purchaseReportSQL = "
                SELECT 
                    D.Name as DocName,
                    II.Name as ItemName,
                    T.Quantity,
                    T.TotalPrice,
                    T.Date,
                    W.Name as Supplier
                FROM InventoryTransactions T
                JOIN InventoryTransactionDocuments D ON T.InventoryTransactionDocumentId = D.Id
                JOIN InventoryItems II ON T.InventoryItem_Id = II.Id
                LEFT JOIN Warehouses W ON T.SourceWarehouseId = W.Id
                WHERE T.Date >= '$startSQL' AND T.Date <= '$endSQL'
                ORDER BY T.Date DESC";

            $prRes = sqlsrv_query($conn, $purchaseReportSQL) or die("SQL Error: $purchaseReportSQL : ". print_r(sqlsrv_errors(), true));
            $purchaseHistory = [];
            while($row = sqlsrv_fetch_array($prRes, SQLSRV_FETCH_ASSOC)) {
                $purchaseHistory[] = $row;
            }
            ?>
        <div class="max-w-7xl mx-auto px-4 mt-8 no-print">
            <div class="bg-white rounded-3xl shadow-sm border border-gray-200 overflow-hidden">
                <div class="p-5 bg-indigo-600 flex justify-between items-center">
                    <h3 class="font-bold text-white text-xs uppercase tracking-widest">Web Purchase Audit</h3>
                    <span class="text-[10px] text-emerald-100 font-bold uppercase">Verified Transactions</span>
                    <a href="?view=create_purchase" name="save_purchase" class="bg-indigo-600 text-white px-10 py-4 rounded-2xl font-black uppercase tracking-widest shadow-xl shadow-indigo-200 hover:bg-indigo-700 active:scale-95 transition-all">
                                    New Purchase
                                </a>
                </div>
                <div class="p-4">
                    <table id="purchaseHistoryTable" class="w-full text-sm">
                        <thead>
                            <tr class="text-slate-400 text-[10px] font-bold uppercase">
                                <th class="p-4">Date</th>
                                <th class="p-4">Supplier</th>
                                <th class="p-4">Item</th>
                                <th class="p-4 text-center">Qty</th>
                                <th class="p-4 text-right">Price</th>
                                <th class="p-4 text-right">Total Cost</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-slate-100">
                            <?php foreach($purchaseHistory as $ph): ?>
                            <tr>
                                <td class="p-4 text-xs text-slate-500"><?= $ph['Date']->format('d M H:i') ?></td>
                                <td class="p-4 font-bold text-slate-700"><?= $ph['Supplier'] ?></td>
                                <td class="p-4 text-slate-600"><?= $ph['ItemName'] ?></td>
                                <td class="p-4 text-center font-mono"><?= number_format($ph['Quantity'], 1) ?></td>
                                <td class="p-4 text-right font-mono"><?= number_format($ph['TotalPrice']/$ph['Quantity'], 2) ?></td>
                                <td class="p-4 text-right font-black text-emerald-600"><?= number_format($ph['TotalPrice'], 2) ?></td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>