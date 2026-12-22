<?php

namespace App\Http\Controllers;

use App\Services\HistoricalSalesImport;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class AdminHistoricalSaleController extends Controller
{
    public function index(): View
    {
        return view('admin.historical-sales');
    }

    public function preview(Request $request, HistoricalSalesImport $import): Response
    {
        $request->validate(['sheet' => ['required', 'file', 'extensions:csv', 'max:1024']]);
        $rows = $import->preview($request->file('sheet')->get());
        $token = (string) Str::uuid();

        // Bind the reviewed amounts to this session without retaining customer names.
        $review = [];
        foreach ($rows as $number => $row) {
            if (in_array($row['state'], ['ready', 'review'], true)) {
                $review[$number] = Arr::except($row, ['customer', 'reason']);
            }
        }
        Cache::put('sales-preview:'.$token, $review, now()->addMinutes(15));
        $request->session()->put('sales_preview', $token);

        return response()->view('admin.historical-sales', compact('rows', 'token'))
            ->header('Cache-Control', 'private, no-store');
    }

    public function store(Request $request, HistoricalSalesImport $import): RedirectResponse
    {
        $data = $request->validate([
            'token' => ['required', 'uuid'],
            'selected' => ['required', 'array', 'list', 'min:1', 'max:500'],
            'selected.*' => ['required', 'integer', 'min:2', 'distinct'],
        ]);

        try {
            $key = 'sales-preview:'.$data['token'];
            if ($request->session()->get('sales_preview') !== $data['token'] || ! is_array($rows = Cache::get($key))) {
                throw ValidationException::withMessages(['sheet' => 'This preview expired. Preview the sheet again.']);
            }
            $cents = $import->store($rows, $data['selected']);
        } catch (ValidationException $exception) {
            throw $exception->redirectTo(route('admin.historical-sales.index'));
        }

        Cache::forget($key);
        $request->session()->forget('sales_preview');
        $count = count($data['selected']);

        return redirect()->route('admin.expenses.index', ['period' => 'tracker'])
            ->with('historical_import', 'Imported '.$count.' past '.Str::plural('sale', $count).' totaling ₱'.number_format($cents / 100, 2).'.');
    }
}
