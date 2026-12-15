<?php

namespace App\Http\Controllers\Owner;

use App\Http\Controllers\Controller;
use App\Http\Requests\Owner\ChangeInvoiceRequest;
use App\Http\Requests\Owner\GrantInvoiceAccessRequest;
use App\Http\Requests\Owner\InvoiceIndexRequest;
use App\Http\Resources\InvoiceResource;
use App\Models\Invoice;
use App\Services\InvoiceAccessManager;
use App\Services\InvoiceControls;
use App\Services\InvoicePayos;
use App\Services\InvoiceQueries;
use App\Services\PayosGateway;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class InvoiceController extends Controller
{
    public function __construct(private readonly InvoiceQueries $queries, private readonly InvoiceAccessManager $accessManager) {}

    public function index(InvoiceIndexRequest $request): AnonymousResourceCollection
    {
        $filters = $request->validated();

        return InvoiceResource::collection($this->queries->query($filters)
            ->with('representativeAssignment.tenantStay.tenant')
            ->withMax(['payments as latest_paid_at' => fn ($payments) => $payments->effective()], 'paid_at')
            ->orderByDesc('invoices.billing_month')->orderByDesc('invoices.id')
            ->paginate($filters['per_page'] ?? 15)->withQueryString());
    }

    public function summary(InvoiceIndexRequest $request): JsonResponse
    {
        $today = now()->toDateString();
        $buckets = $this->queries->query($request->validated())->toBase()->select([])
            ->selectRaw("CASE
                WHEN balances.payment_status = 'paid' THEN 'paid'
                WHEN invoices.due_date < ? THEN 'overdue'
                ELSE 'open' END AS bucket", [$today])
            ->selectRaw("COUNT(*) AS invoice_count,
                SUM(CASE WHEN balances.payment_status = 'paid' THEN balances.paid_amount ELSE balances.outstanding_amount END) AS amount")
            ->whereIn('balances.payment_status', ['paid', 'unpaid', 'partially_paid'])
            ->groupBy('bucket')->get()->keyBy('bucket');

        $summary = [];
        foreach (['paid', 'open', 'overdue'] as $key) {
            $row = $buckets->get($key);
            $summary[$key] = [
                'count' => (int) ($row->invoice_count ?? 0),
                'amount' => (string) BigDecimal::of((string) ($row->amount ?? 0))->toScale(2, RoundingMode::HALF_UP),
            ];
        }

        return response()->json(['data' => $summary]);
    }

    public function show(Invoice $invoice): InvoiceResource
    {
        return $this->resource($invoice);
    }

    public function change(ChangeInvoiceRequest $request, Invoice $invoice, InvoiceControls $controls): JsonResponse
    {
        $result = $controls->change($invoice, $request->validated(), $request->user('web')->id);

        return response()->json(['replayed' => $result['replayed'], 'data' => $this->resource($result['invoice'])]);
    }

    public function access(GrantInvoiceAccessRequest $request, Invoice $invoice): JsonResponse
    {
        $result = $this->accessManager->grant($invoice, $request->validated(), $request->user('web')->id);

        return response()->json(['message' => 'Đã cấp quyền xem hóa đơn.', 'data' => $this->resource($result)]);
    }

    public function revokeAccess(Invoice $invoice): JsonResponse
    {
        $result = $this->accessManager->revoke($invoice);

        return response()->json(['message' => 'Đã thu hồi quyền xem hóa đơn.', 'data' => $this->resource($result)]);
    }

    private function resource(Invoice $invoice): InvoiceResource
    {
        $detail = $this->queries->query(detail: true)->findOrFail($invoice->id);
        if (app(PayosGateway::class)->configured()) {
            $detail->setAttribute('payos_review_transfers', app(InvoicePayos::class)->reviewTransfers($invoice));
        }

        return new InvoiceResource($detail);
    }
}
