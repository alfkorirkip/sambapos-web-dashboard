<div class="max-w-4xl mx-auto p-4 mt-6">
            <div class="bg-white rounded-3xl shadow-xl overflow-hidden">
                <div class="p-6 bg-indigo-600 text-white text-center">
                    <h2 class="text-xl font-black uppercase">Post New Purchase</h2>
                    <p class="text-xs text-indigo-200">This will update your Inventory Stock levels</p>
                </div>

                <?php if(isset($success_msg)): ?>
                    <div class="bg-emerald-100 text-emerald-700 p-4 text-center font-bold text-sm"><?= $success_msg ?></div>
                <?php endif; ?>

                <form method="POST" class="p-8 space-y-6">
                    <div>
                        <label class="text-[10px] font-bold text-gray-400 uppercase ml-2">Supplier Name</label>
                        <input type="text" name="supplier_name" list="supplierList" required placeholder="Type Supplier Name..." 
                               class="w-full mt-1 p-4 bg-gray-50 border-2 border-gray-100 rounded-2xl focus:border-indigo-500 outline-none">
                        <datalist id="supplierList">
                            <?php 
                            // Query to get existing Suppliers (Warehouses other than ID 1)
                            $getSups = sqlsrv_query($conn, "SELECT Name FROM Warehouses WHERE Id != 1");
                            while($s = sqlsrv_fetch_array($getSups, SQLSRV_FETCH_ASSOC)) {
                                echo "<option value='".htmlspecialchars($s['Name'])."'>";
                            }
                            ?>
                        </datalist>
                    </div>
                    
                    <div class="">
                        <div class="">
                            <div class="hidden md:grid md:grid-cols-12 gap-4 text-[10px] font-bold text-gray-400 uppercase mb-4 px-4">
                                <div class="col-span-3">Inventory Item</div>
                                <div class="col-span-2 text-center">Qty</div>
                                <div class="col-span-2 text-center">Unit</div>
                                <div class="col-span-2 text-center">Price</div>
                                <div class="col-span-2 text-right">Total</div>
                                <div class="col-span-1"></div>
                            </div>

                            <div id="purchaseBody" class="space-y-4 md:space-y-2">
                                <div class="item-row bg-gray-50 md:bg-transparent p-4 md:p-0 rounded-2xl md:rounded-none border md:border-0 border-gray-200 md:grid md:grid-cols-12 md:gap-4 md:items-center">
                                    
                                    <div class="col-span-3 mb-4 md:mb-0">
                                        <label class="md:hidden text-[10px] font-bold text-gray-400 uppercase block mb-1">Item</label>
                                        <select name="item_ids[]" class="item-select w-full p-3 bg-white md:bg-gray-50 rounded-xl text-sm border-0 focus:ring-2 focus:ring-indigo-500" onchange="updateRowUnit(this)">
                                            <option value="">Search Item...</option>
                                            <?php foreach($inventoryList as $i): ?>
                                                <option value="<?= $i['Id'] ?>"><?= $i['Name'] ?></option>
                                            <?php endforeach; ?>
                                        </select>
                                    </div>

                                    <div class="col-span-4 grid grid-cols-2 gap-3 md:contents">
                                        <div class="md:col-span-2">
                                            <label class="md:hidden text-[10px] font-bold text-gray-400 uppercase block mb-1">Qty</label>
                                            <input type="number" step="0.01" name="qtys[]" required placeholder="0" class="qty-input w-full p-3 bg-white md:bg-gray-50 rounded-xl text-sm text-center border-0">
                                        </div>
                                        <div class="md:col-span-2">
                                            <label class="md:hidden text-[10px] font-bold text-gray-400 uppercase block mb-1">Unit</label>
                                            <input type="text" step="0.1" name="units[]" readonly placeholder="Unit" class="unit-badge w-full p-3 bg-white md:bg-gray-50 rounded-xl text-sm text-center border-0">
                                        </div>
                                    </div>

                                    <div class="col-span-4 grid grid-cols-2 gap-3 md:contents">
                                        <div class="md:col-span-2">
                                            <label class="md:hidden text-[10px] font-bold text-gray-400 uppercase block mb-1">Price</label>
                                            <input type="number" step="0.01" name="prices[]" required placeholder="0.00" class="price-input w-full p-3 bg-white md:bg-gray-50 rounded-xl text-sm text-center border-0">
                                        </div>
                                    </div>

                                    <div class="col-span-3 flex justify-between items-center mt-4 md:mt-0 md:contents">
                                        <div class="md:col-span-2 text-right">
                                            <label class="md:hidden text-[10px] font-bold text-gray-400 uppercase block">Line Total</label>
                                            <span class="line-total font-mono font-bold text-indigo-600">0.00</span>
                                        </div>
                                        <div class="md:col-span-1 text-right">
                                            <button type="button" onclick="removeRow(this)" class="bg-red-50 md:bg-transparent text-red-500 p-2 md:p-0 rounded-lg text-xl">
                                                <span class="md:hidden text-xs font-bold uppercase mr-1">Remove</span>×
                                            </button>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>
                        
                        <div class="mt-8 flex flex-col md:flex-row justify-between items-center bg-slate-50 p-6 rounded-3xl gap-6">
                            <button type="button" onclick="addRow()" class="bg-white border-2 border-indigo-100 text-indigo-600 px-6 py-2 rounded-xl font-bold text-xs uppercase hover:bg-indigo-50 transition-all shadow-sm">
                                + Add Line Item
                            </button>
                            
                            <div class="flex items-center space-x-8">
                                <div class="text-right">
                                    <p class="text-[10px] font-bold text-gray-400 uppercase">Grand Total</p>
                                    <h3 id="grandTotal" class="text-3xl font-black text-indigo-600 tracking-tighter">0.00</h3>
                                </div>
                                <button type="submit" name="save_purchase" class="bg-indigo-600 text-white px-10 py-4 rounded-2xl font-black uppercase tracking-widest shadow-xl shadow-indigo-200 hover:bg-indigo-700 active:scale-95 transition-all">
                                    Save Transaction
                                </button>
                            </div>
                        </div>
                    </div>
                    
                    <a href="?view=purchases" class="block text-center text-xs text-gray-400 font-bold uppercase hover:text-indigo-600">Back to Purchases</a>
                </form>
            </div>
        </div>