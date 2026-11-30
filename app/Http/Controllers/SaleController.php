<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreSaleRequest;
use App\Models\Sale;
use App\Services\AccountingService;
use App\Services\SaleService;
use DomainException;
use Illuminate\Http\Request;
use Throwable;

class SaleController extends Controller
{
    public function __construct(private readonly SaleService $saleService,
    private readonly AccountingService $accounting)
    {
    }

    public function index(){
        $sales = Sale::orderBy('Invoice_number', 'DESC')->simplePaginate(10, ['*'], 'completed_page');
        $salesCount = Sale::count();
        $salesTransaction = Sale::sum('total_price');

        return view('sales.index', compact('sales','salesCount','totalSalesTransaction'));
    }

    public function create(){
        return view('sales.create', $this->saleService->createFormData() + [
            'checkAccount' => $this->accounting->assetAccountsAreEmpty() ? 'kosong' : '',
        ]);
    }

    public function storeAjax(StoreSaleRequest $request){
        try{
            $sale = $this->saleService->create($request->validated());
        }catch(DomainException $e){
            return response()->json(['error' => $e->getMessage()], 422);
        }catch(Throwable $e)
        {
            report($e);
            return response()->json(['error' => 'terjadi kesalahan saat menyimpan penjualan'], 500);
        }

        return response()->json([
            'success' => true,
            'sale_id' => $sale->id,
            'redirect' => route('sales.index'),
        ]);
    }

    public function show(Sale $sale){
        $sale->load(['customer','saleDetail.product','user']);

        return view('sales.detail',[
            'sale' => $sale,
            'customer' => $sale->customer,
            'saleDetails' => $sale->saleDetails,
        ]);
    }

    public function query(Request $request){
        return response()->json($this->saleService->searchProducts((string) $request->get('search', '')));
    }


}
