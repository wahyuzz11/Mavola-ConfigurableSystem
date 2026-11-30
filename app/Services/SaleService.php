<?php

namespace App\Services;

use App\Http\Controllers\ConfigurationController;
use App\Http\Controllers\JournalEntryController;
use App\Models\Sale;
use App\Models\Product;
use App\Models\ProductBatch;
use App\Models\SaleDetail;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use DomainException;
use Illuminate\Support\Carbon;
use App\Models\JournalEntry;
use App\Models\Configuration;
use App\Models\SubConfiguration;

class SaleService
{

    public function create(array $array): Sale{
        return DB::transaction(function () use ($array) {
            $sale = $this->createSaleRecord($array);
            $journal = JournalEntryController::storeJournalSale($array);


            $cogsMethod = ConfigurationController::getOneConfigMethod('cogs_method');
            $expiryConfig = ConfigurationController::getOneConfigMethod('expired_date_settings');

            $totalCogs = 0.0;

            foreach($array['products'] as $product){
                $totalCogs += $this->addSaleDetail($sale, $product, $cogsMethod, $expiryConfig);
            }

            $this->postJournalEntries($sale,$journal,$totalCogs);

            return $sale;
  
        });
    }


    private function createSaleRecord(array $formData): Sale
    {
        return Sale::create([
            'invoice_number' => $formData['invoice_number'],
            'total_sales' => $formData['total_sales'],
            'sale_date' => $formData['sale_date'],
            'delivery_method' => $formData['delivery_method'],
            'payment_methods' => $formData['payment_methods'],
            'cogs_method' => $formData['cogs_method'],
            'global_discount' => $formData['global_discount'],
            'total_discount' => $formData['total_discount'],
            'discount_cashback' => $formData['discount_cashback'],
            'delivery_cost' => $formData['delivery_cost'],
            'customers_id' => $formData['customers_id'],
            'users_id' => auth()->id(),
        ]);
    }

    private function addSaleDetail(Sale $sale, array $detail, $cogsMethod, $expiryConfig): float
    {
        $saleDetail = SaleDetail::create([
            'sales_id' => $sale->id,
            'products_id' => $detail['products_id'],
            'quantity' => $detail['quantity'],
            'subtotal' => $detail['subtotal'],
            'price' => $detail['price'],
        ]);


        return $this->stockOut($saleDetail, $cogsMethod, $expiryConfig);
    }


    private function stockOut(SaleDetail $saleDetail, $cogsMethod, $expiryConfig): float
    {
        $remainingQty = $saleDetail->quantity;
        $product = Product::findOrFail($saleDetail->products_id);

        $batches = ProductBatch::where('products_id', $product->id)
            ->where('empty_status', 0)
            ->when($cogsMethod === 'FIFO', fn($q) => $q->orderBy('purchase_date', 'asc'))
            ->when($cogsMethod === "average", function ($q) use ($expiryConfig) {
                if ($expiryConfig !== null) {
                    return $q->orderByRaw('expired_date IS NULL, expired_date ASC, purchase_date ASC');
                }
                return $q->orderBy('purchase', 'ASC');
            })
            ->lockForUpdate()
            ->get();
        
        $averageCostPerUnit = $cogsMethod === 'average'? $this->averageCost($batches) : null;

        $cogs = 0.0;

        foreach($batches as $batch){
            if($remainingQty == 0){
                break;
            }

            $usedQty = min($batches->stock, $remainingQty);
            $costPerUnit = $cogsMethod === 'FIFO' ? $batch->cost_per_batch : $averageCostPerUnit;

            $cogs += (float) $usedQty * (float) $costPerUnit;

            $batch->stock   -= $usedQty;
            $batch->empty_status = $batch->stock <= 0 ? 1 : 0;
            $batch->save();

            $remainingQty -= $usedQty;

        }

        if ($remainingQty > 0){
            throw new DomainException(
                "Tidak cukup stok untuk {$product->product_name}. Kekurangan: {$remainingQty}. {$product->unit_name}"
            );
        }

        $product->decrement('total_stock', $saleDetail->quantity);

        return $cogs;
    }


    private function averageCost(Collection $batches): float
    {
        $totalStock = $batches->sum('stock');
        $totalValue = $batches->sum(fn($b) => $b->stock * $b->cost_per_batch);

        return $totalStock > 0 ? $totalValue / $totalStock : 0.0;
    }

    private function postJournalEntries(Sale $sale, JournalEntry $journalEntry, float $totalCogs): void
    {
        $accounts  = JournalEntryController::checkSaleAccount($sale);

        $totalDiscount = (float) ($sale->total_discount ?? 0) + (float) ($sale->global_discount ?? 0) + (float) ($sale->discount_cashback ?? 0);

        foreach ($accounts['base_accounts'] as $account) {
            $amount = $account['position'] === 'debit'
                ? $sale->total_price - $totalDiscount : $sale->total_price;

            JournalEntryController::storeJournalEntry($accounts['code'], $account['position'], $amount, $journalEntry->id);
        }

        foreach ($accounts['discount_accounts'] ?? [] as $account) {
            JournalEntryController::storeJournalEntry($account['code'], $account['position'], $totalDiscount, $journalEntry->id);
        }

        foreach ($accounts['cogs_accounts'] ?? [] as $account) {
            JournalEntryController::storeJournalEntry($account['code'], $account['position'], $totalCogs, $journalEntry->id);
        }

        foreach ($accounts['delivery_accounts'] ?? [] as $account) {
            JournalEntryController::storeJournalEntry($account['code'], $account['position'], $sale->delivery_cost, $journalEntry->id);
        }
    }


    public function createFormData(): array
    {
        return [
            'invoiceNumber'      => $this->generateInvoiceNumber(),
            'paymentMethods'     => $this->subConfigs('sale_payment', activeOnly: true),
            'shippingMethods'    => $this->subConfigs('shipping_sale_method', activeOnly: true),
            'discountMethods'    => $this->subConfigs('sale_discount'),
            'discStatus'         => Configuration::where('name', 'sale_discount')->value('status') ?? 0,
            'saleShippingConfig' => SubConfiguration::where('code', 'SHP-S-01')->first(),
        ];
    }

    private function subConfigs(string $configName, bool $activeOnly = false)
    {
        return SubConfiguration::with('configuration')
            ->whereHas('configuration', fn($q) => $q->where('name', $configName))
            ->when($activeOnly, fn($q) => $q->where('status', 1))
            ->get();
    }

    public function generateInvoiceNumber(): string
    {
        $prefix = Carbon::now()->format('Y_m_d');

        $last = Sale::where('invoice_number', 'like', $prefix . '_%')
            ->orderByDesc('invoice_number')
            ->value('invoice_number');

        $sequence = $last ? ((int) substr($last, -3)) + 1 : 1;

        return $prefix . '_' . str_pad($sequence, 3, '0', STR_PAD_LEFT);
    }

    public function searchProducts(string $search)
    {
        return Product::where('total_stock', '>', 0)
            ->when($search !== '', fn($q) => $q->where(function ($q) use ($search) {
                $q->where('product_name', 'LIKE', "%{$search}%")
                    ->orWhere('product_code', 'LIKE', "%{$search}%");
            }))
            ->limit(20)
            ->get(['id', 'product_name', 'price', 'total_stock']);
    }
}
