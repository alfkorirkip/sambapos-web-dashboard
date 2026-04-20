<?php
            if (isset($_POST['print_ticket_id'])) {
                $ticketId = $_POST['print_ticket_id'];
                
                // We update the 'Note' field of the ticket. 
                // SambaPOS 4 rules can easily read this field.
                $sql = "UPDATE Tickets SET Note = 'PRINT_REQUESTED' WHERE Id = ?";
                $params = array($ticketId);
                $stmt = sqlsrv_query($conn, $sql, $params);
                
                if ($stmt) {
                    echo "<script>alert('Print command sent to station.');</script>";
                }
            }
        ?>
        <?php
        // --- ACTIVE ORDERS LOGIC ---
        $activeTicketsSQL = "
            SELECT 
                T.Id, 
                T.TicketNumber, 
                T.TotalAmount, 
                T.RemainingAmount,
                T.Date,
                T.LastModifiedUserName,
                E.Name as TableName,
                (SELECT COUNT(*) FROM Orders WHERE TicketId = T.Id) as ItemCount
            FROM Tickets T
            LEFT JOIN TicketEntities TE ON T.Id = TE.Ticket_Id
            LEFT JOIN Entities E ON TE.EntityId = E.Id
            WHERE T.IsClosed = 0
            ORDER BY T.Date DESC";

        $ticketsRes = sqlsrv_query($conn, $activeTicketsSQL);
        $activeTickets = [];
        if($ticketsRes) while($row = sqlsrv_fetch_array($ticketsRes, SQLSRV_FETCH_ASSOC)) $activeTickets[] = $row;

        // --- SETTLE LOGIC ---
        if (isset($_POST['settle_ticket_ids'])) {
            $ticketId = $_POST['settle_ticket_id'];
            $user = $_SESSION['user_name'];
            
            // In a real SambaPOS environment, settling requires creating an Account Transaction.
            // For a simple web-bypass, we update the ticket status. 
            // WARNING: This doesn't open the cash drawer, it just marks the bill as paid in the DB.
            $settleSQL = "UPDATE Tickets SET IsClosed = 1, LastOrderDate = GETDATE() WHERE Id = ?";
            $stmt = sqlsrv_query($conn, $settleSQL, array($ticketId));
            
            if ($stmt) {
                $success_msg = "Ticket #$ticketId has been settled.";
                header("Refresh:0; url=?view=orders"); // Refresh to update list
            }
        }

        // --- VIEW BILL LOGIC WITH PAYMENTS ---
        $billItems = [];
        $pastPayments = [];
        $currentTicket = null;
        $totalPaid = 0;

        if (isset($_GET['view_bill_id'])) {
            $ticketId = $_GET['view_bill_id'];
            
            // 1. Fetch Ticket Header
            $headerSQL = "SELECT T.TicketNumber, T.TotalAmount, E.Name as TableName 
                          FROM Tickets T 
                          LEFT JOIN TicketEntities TE ON T.Id = TE.Ticket_Id 
                          LEFT JOIN Entities E ON TE.EntityId = E.Id 
                          WHERE T.Id = ?";
            $hRes = sqlsrv_query($conn, $headerSQL, array($ticketId));
            $currentTicket = sqlsrv_fetch_array($hRes, SQLSRV_FETCH_ASSOC);

            // 2. Fetch Line Items
            $itemsSQL = "SELECT MenuItemName, Quantity, Price, (Quantity * Price) as Total 
                         FROM Orders WHERE TicketId = ?";
            $iRes = sqlsrv_query($conn, $itemsSQL, array($ticketId));
            while($row = sqlsrv_fetch_array($iRes, SQLSRV_FETCH_ASSOC)) {
                $billItems[] = $row;
            }

            // 3. Fetch Existing Payments
            $paySQL = "SELECT Name, Amount, Date FROM Payments WHERE TicketId = ?";
            $pRes = sqlsrv_query($conn, $paySQL, array($ticketId));
            while($row = sqlsrv_fetch_array($pRes, SQLSRV_FETCH_ASSOC)) {
                $pastPayments[] = $row;
                $totalPaid += $row['Amount'];
            }
        }
        ?>
        <?php if (isset($_GET['view_bill_id']) && $currentTicket): 
            $balanceDue = $currentTicket['TotalAmount'] - $totalPaid;
        ?>
        <div class="fixed inset-0 bg-slate-900/60 backdrop-blur-sm z-[100] flex items-end md:items-center justify-center">
            <div class="bg-white w-full max-w-md rounded-t-3xl md:rounded-3xl shadow-2xl overflow-hidden flex flex-col max-h-[90vh]">
                
                <div class="p-6 text-center border-b border-dashed border-slate-200 relative">
                    <form method="POST" class="absolute right-6 top-6">
                        <input type="hidden" name="print_ticket_id" value="<?= $_GET['view_bill_id'] ?>">
                        <button type="submit" class="p-2 bg-indigo-50 text-indigo-600 rounded-xl hover:bg-indigo-100 transition-colors">
                            <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17 17h2a2 2 0 002-2v-4a2 2 0 00-2-2H5a2 2 0 00-2 2v4a2 2 0 002 2h2m2 4h6a2 2 0 002-2v-4a2 2 0 00-2-2H9a2 2 0 00-2 2v4a2 2 0 002 2zm8-12V5a2 2 0 00-2-2H9a2 2 0 00-2 2v4h10z"></path>
                            </svg>
                        </button>
                    </form>

                    <h2 class="text-xl font-black text-slate-800"><?= $currentTicket['TableName'] ?? 'Walk-In' ?></h2>
                    <p class="text-[10px] font-bold text-slate-400 uppercase tracking-tighter">Ticket #<?= $currentTicket['TicketNumber'] ?></p>
                </div>

                <div class="p-6 overflow-y-auto space-y-6">
                    <section>
                        <h4 class="text-[10px] font-black text-slate-400 uppercase mb-3 tracking-widest">Orders</h4>
                        <table class="w-full text-sm">
                            <tbody class="divide-y divide-slate-50">
                                <?php foreach ($billItems as $item): ?>
                                <tr>
                                    <td class="py-2 text-slate-700"><?= $item['MenuItemName'] ?> <span class="text-slate-400 text-xs1">x<?= number_format($item['Quantity'], 0) ?></span><span class="text-slate-400 text-xs1"> @<?= number_format($item['Price'], 0) ?></span></td>
                                    <td class="py-2 text-right text-slate-900 font-bold"><?= number_format($item['Total'], 2) ?></td>
                                </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </section>

                    <?php if (!empty($pastPayments)): ?>
                    <section class="bg-indigo-50/50 p-4 rounded-2xl border border-indigo-100">
                        <h4 class="text-[10px] font-black text-indigo-400 uppercase mb-2 tracking-widest">Payments</h4>
                        <table class="w-full text-xs">
                            <tbody>
                                <?php foreach ($pastPayments as $p): ?>
                                <tr class="text-indigo-700">
                                    <td class="py-1 italic"><?= $p['Name'] ?> (<?= $p['Date']->format('g:i a') ?>)</td>
                                    <td class="py-1 text-right font-bold">-<?= number_format($p['Amount'], 2) ?></td>
                                </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </section>
                    <?php endif; ?>
                </div>

                <div class="p-6 bg-slate-900 text-white shrink-0">
                    <div class="flex justify-between items-center mb-1 opacity-60">
                        <span class="text-[10px] font-bold uppercase">Total Bill</span>
                        <span class="text-sm font-bold font-mono"><?= number_format($currentTicket['TotalAmount'], 2) ?></span>
                    </div>
                    <div class="flex justify-between items-center mb-4">
                        <span class="text-xs font-bold uppercase">Balance Due</span>
                        <span class="text-3xl font-black text-emerald-400 font-mono"><?= number_format($balanceDue, 2) ?></span>
                    </div>
                    
                    <?php if ($balanceDue > 0): ?>
                    <div class="p-6 bg-slate-50 border-t border-slate-100">
                        <div class="mb-4">
                            <label class="text-[10px] font-black text-slate-400 uppercase tracking-widest block mb-2">Amount to Pay Now</label>
                            <div class="relative">
                                <span class="absolute left-4 top-1/2 -translate-y-1/2 text-slate-400 font-bold">KES</span>
                                <input type="number" id="partial_amount" name="amount" 
                                       value="<?= $balanceDue ?>" 
                                       max="<?= $balanceDue ?>"
                                       class="w-full pl-12 pr-4 py-4 bg-white border-2 border-indigo-100 rounded-2xl font-mono text-xl text-slate-900 outline-none focus:border-indigo-500 transition-all">
                            </div>
                            <p class="text-[10px] text-slate-400 mt-2 italic">Remaining Balance: KES <?= number_format($balanceDue, 2) ?></p>
                        </div>

                        <div id="mpesa-phone-section" class="hidden mb-4 animate-in fade-in zoom-in">
                            <label class="text-[10px] font-black text-emerald-500 uppercase tracking-widest block mb-2">M-Pesa Number</label>
                            <input type="number" id="k2_phone" class="w-full p-4 bg-white border-2 border-emerald-100 rounded-2xl font-mono text-lg text-slate-900 outline-none" placeholder="2547...">
                        </div>

                        <div class="grid grid-cols-2 gap-3">
                            <button type="button" onclick="handleMpesaClick()" class="bg-emerald-600 text-white p-4 rounded-2xl font-black text-xs uppercase shadow-lg shadow-emerald-100">
                                Mpesa Push
                            </button>
                            <button type="button" onclick="submitPartialCash()" class="bg-slate-800 text-white p-4 rounded-2xl font-black text-xs uppercase shadow-lg shadow-slate-200">
                                Cash
                            </button>
                        </div>
                    </div>
                    <div id="pollingOverlay" class="hidden fixed inset-0 bg-indigo-900/90 backdrop-blur-md z-[200] flex flex-col items-center justify-center text-white text-center p-6">
                        <div class="w-16 h-16 border-4 border-emerald-400 border-t-transparent rounded-full animate-spin mb-6"></div>
                        <h2 class="text-2xl font-black uppercase tracking-tighter">Waiting for Payment</h2>
                        <p class="text-indigo-200 text-sm mt-2">The customer has been prompted to enter their M-Pesa PIN on their phone.</p>
                        <button onclick="location.reload()" class="mt-8 text-[10px] font-bold uppercase border border-indigo-500 px-4 py-2 rounded-lg text-indigo-400">Cancel & Refresh</button>
                    </div>

                    <script>
                        function handleMpesaClick() {
                            const amount = document.getElementById('partial_amount').value;
                            const phoneInput = document.getElementById('mpesa-phone-section');
                            
                            if (phoneInput.classList.contains('hidden')) {
                                phoneInput.classList.remove('hidden');
                                return;
                            }

                            const phone = document.getElementById('k2_phone').value;
                            if (phone.length < 10) { alert('Enter valid phone'); return; }

                            // Execute the Kopo Kopo Push for the PARTIAL amount
                            executeK2Push(<?= $_GET['view_bill_id'] ?>, amount, phone);
                        }

                        function submitPartialCash() {
                            const amount = document.getElementById('partial_amount').value;
                            if (confirm('Confirm Cash Payment of KES ' + amount + '?')) {
                                const form = document.getElementById('settleForm');
                                document.getElementById('payment_method').value = 'Cash';
                                // Ensure the hidden amount field is updated to the partial amount
                                form.querySelector('input[name="amount"]').value = amount;
                                form.submit();
                            }
                        }

                        function executeK2Push(ticketId, amount) {
                            let phone = document.getElementById('k2_phone').value;
                            if (phone.length < 9) { alert('Please enter a valid phone number'); return; }
                            
                            // Normalize phone to 254...
                            if (phone.startsWith('0')) phone = '254' + phone.substring(1);
                            if (!phone.startsWith('254')) phone = '254' + phone;

                            // Show the "Waiting for Customer" Overlay
                            document.getElementById('pollingOverlay').classList.remove('hidden');

                            // Fire the PHP request to Kopo Kopo
                            $.post('kopo.php?action=stk', {
                                ticket_id: ticketId,
                                amount: amount,
                                phone: phone
                            }, function(response) {
                                console.log("K2 Request Sent:", response);
                                // Start checking the DB every 3 seconds
                                const json = JSON.stringify(response);
                                if(response.status == 'success') startPolling(ticketId);
                                else alert(response);
                            }).fail(function(e, r) {
                                alert(e.responseText);
                                location.reload();
                            });
                        }

                        function startPolling(ticketId) {
                            const interval = setInterval(function() {
                                $.get('check_ticket_status.php?id=' + ticketId, function(status) {
                                    if (status.trim() === 'Closed') {
                                        clearInterval(interval);
                                        // Success animation
                                        document.getElementById('polling-status-text').innerHTML = "PAYMENT VERIFIED!";
                                        setTimeout(() => { window.location.href = '?view=orders'; }, 1500);
                                    }
                                });
                            }, 3000);
                        }
                    </script>
                    <?php else: ?>
                        <div class="bg-emerald-500/20 text-emerald-400 p-3 rounded-xl text-center font-bold text-xs uppercase">Bill Fully Paid</div>
                    <?php endif; ?>
                    
                    <a href="?view=orders" class="block text-center mt-4 text-slate-500 font-bold text-[10px] uppercase">Back to Orders</a>
                </div>
            </div>
        </div>
        <?php else : ?>
        <div class="max-w-4xl mx-auto p-4 space-y-4">
            <div class="flex justify-between items-center mb-6">
                <h2 class="text-2xl font-black text-slate-800 uppercase italic">Active Floor</h2>
                <span class="bg-indigo-100 text-indigo-600 px-3 py-1 rounded-full text-[10px] font-bold uppercase">
                    <?= count($activeTickets) ?> Open Tables
                </span>
            </div>

            <?php if (empty($activeTickets)): ?>
                <div class="bg-white rounded-3xl p-12 text-center border-2 border-dashed border-slate-200">
                    <p class="text-slate-400 font-bold italic uppercase">All tables are clear.</p>
                </div>
            <?php endif; ?>

            <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                <?php foreach ($activeTickets as $ticket): ?>
                <div class="bg-white rounded-3xl p-6 shadow-sm border border-slate-100 flex flex-col justify-between">
                    <div class="flex justify-between items-start mb-4">
                        <div>
                            <h3 class="text-xl font-black text-slate-900"><?= $ticket['TableName'] ?? 'Walk-In' ?></h3>
                            <p class="text-[10px] font-bold text-slate-400 uppercase tracking-widest">
                                Ticket #<?= $ticket['TicketNumber'] ?> • <?= $ticket['ItemCount'] ?> Items
                            </p>
                            <p class="text-[10px] font-bold text-slate-400 uppercase tracking-widest">
                                User • <?= $ticket['LastModifiedUserName'] ?>
                            </p>
                        </div>
                        <div class="text-right">
                            <span class="text-2xl font-black text-indigo-600 font-mono">
                                <?= number_format($ticket['TotalAmount'], 2) ?>
                            </span>
                        </div>
                    </div>

                    <div class="flex items-center justify-between mt-4 pt-4 border-t border-slate-50">
                        <span class="text-[10px] font-bold text-slate-400 uppercase italic">
                            Open for <?= $ticket['Date']->diff(new DateTime())->format('%h hrs %i mins') ?>
                        </span>
                        
                        <a href="?view=orders&view_bill_id=<?= $ticket['Id'] ?>" class="bg-emerald-500 text-white px-5 py-2 rounded-xl font-black text-[10px] uppercase shadow-md transition-all active:scale-95">
                                View/Settle
                            </a>
                    </div>
                </div>
                <?php endforeach; ?>
            </div>
        </div>
        <?php endif; ?>