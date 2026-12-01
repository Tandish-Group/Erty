<?php

namespace App\Http\Controllers\Business\Rent;

use App\Http\Controllers\Controller;
use App\Models\TenantPayment;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

class PaymentReconciliationController extends Controller
{
    /**
     * Reconciliation page — stats only; panels load via AJAX.
     */
    public function index()
    {
        $userId = business_owner_id();

        $unmatchedPaymentsCount = TenantPayment::whereNull('receipt_path')->where('entry_type', 'payment')->where('payment_status', '!=', TenantPayment::REVERSED)
            ->whereHas('tenant', fn($q) => $q->where('managed_by', $userId))
            ->count();

        $recentMatchesCount = DB::table('payment_receipt_staging as s')
            ->join('tenant_payments as p', 'p.id', '=', 's.matched_payment_id')
            ->join('tenant_management as tm', 'tm.id', '=', 'p.tenant_id')
            ->where('s.user_id', $userId)
            ->tap(fn ($q) => app(\App\Services\Access\PropertyAccess::class)->constrain($q, 'tm.complex_id', ['residential' => 'tm.residential_unit_id', 'commercial' => 'tm.commercial_unit_id']))
            ->where('s.matched', true)
            ->where('s.matched_at', '>=', now()->subDays(30))
            ->count();

        return view('pages.business.tenant.payment-reconciliation', compact('unmatchedPaymentsCount', 'recentMatchesCount'));
    }

    /**
     * AJAX: payments that have no proof of payment yet, newest first, 25 per page.
     */
    public function getUnmatchedPayments(Request $request)
    {
        $request->validate([
            'date_from' => 'nullable|date',
            'date_to' => 'nullable|date',
            'tenant_search' => 'nullable|string|max:100',
            'page' => 'nullable|integer|min:1',
        ]);

        $query = TenantPayment::whereNull('receipt_path')->where('entry_type', 'payment')->where('payment_status', '!=', TenantPayment::REVERSED)
            ->whereHas('tenant', fn ($q) => $q->where('managed_by', business_owner_id()))
            ->with(['tenant.tenantProfile', 'invoice']);

        if ($request->filled('date_from')) {
            $query->whereDate('payment_date', '>=', $request->date_from);
        }
        if ($request->filled('date_to')) {
            $query->whereDate('payment_date', '<=', $request->date_to);
        }
        if ($request->filled('tenant_search')) {
            $term = '%' . mb_strtolower(trim($request->tenant_search)) . '%';
            $query->where(function ($q) use ($term) {
                $q->whereHas('tenant.tenantProfile', fn ($p) => $p
                        ->whereRaw('LOWER(tenant_name) LIKE ?', [$term])
                        ->orWhereRaw('LOWER(business_name) LIKE ?', [$term])
                        ->orWhereRaw('LOWER(tenant_email) LIKE ?', [$term]))
                  ->orWhereHas('tenant', fn ($t) => $t->whereRaw('LOWER(tenancy_ref) LIKE ?', [$term]))
                  ->orWhereRaw('LOWER(transaction_reference) LIKE ?', [$term]);
            });
        }

        $page = $query->orderByDesc('payment_date')->orderByDesc('id')->paginate(25, ['*'], 'page', $request->integer('page', 1));

        return response()->json([
            'data' => collect($page->items())->map(function (TenantPayment $p) {
                $profile = $p->tenant?->tenantProfile;
                return [
                    'id' => $p->id,
                    'payment_date' => $p->payment_date?->format('d M Y'),
                    'tenant_name' => $profile?->tenant_name ?: ($profile?->business_name ?: 'Unknown tenant'),
                    'tenancy_ref' => $p->tenant?->tenancy_ref ?? '—',
                    'invoice_number' => $p->invoice?->invoice_number ?? $p->invoice?->combined_invoice_number,
                    'amount' => money($p->amount_paid, $p->tenant?->currency),
                    'payment_method' => ucfirst($p->payment_method_label),
                    'transaction_reference' => $p->transaction_reference,
                ];
            }),
            'meta' => [
                'total' => $page->total(),
                'page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'from' => $page->firstItem(),
                'to' => $page->lastItem(),
            ],
        ]);
    }

    /**
     * Attach proof of payment (a receipt photo or PDF) to one recorded payment. The payment fixes the tenancy and
     * property, so team members limited to their properties can attach proof to their own payments.
     */
    public function attachReceipt(Request $request, int $payment)
    {
        $request->validate(['receipt' => 'required|file|max:5120|mimes:jpg,jpeg,png,pdf'],
            ['receipt.mimes' => 'Attach a JPG, PNG or PDF file.', 'receipt.max' => 'The file must be 5 MB or smaller.']);
        $userId = business_owner_id();
        $record = TenantPayment::whereNull('receipt_path')->where('entry_type', 'payment')->where('payment_status', '!=', TenantPayment::REVERSED)
            ->whereHas('tenant', fn ($q) => $q->where('managed_by', $userId))->find($payment);
        if (!$record) {
            return response()->json(['message' => 'Payment not found, or it already has proof attached.'], 404);
        }

        $file = $request->file('receipt');
        $business = \App\Models\Business::where('user_id', $userId)->value('business_name') ?? 'business';
        $tenancyRef = $record->tenant?->tenancy_ref ?? 'unknown';
        $name = 'receipt_' . ($record->invoice?->invoice_number ?? $record->id) . '_' . now()->format('Y-m-d_H-i-s') . '.' . strtolower($file->getClientOriginalExtension());
        $path = $file->storeAs('users/' . $business . '/tenants/' . $tenancyRef . '/payments/receipts', $name, 'public');

        DB::transaction(function () use ($record, $path, $file, $userId) {
            $record->update(['receipt_path' => $path]);
            // Kept as the record of what was attached and when (Recently attached).
            DB::table('payment_receipt_staging')->insert([
                'user_id' => $userId, 'original_filename' => $file->getClientOriginalName(), 'file_path' => $path,
                'file_size' => $file->getSize(), 'mime_type' => $file->getMimeType(),
                'matched' => true, 'matched_payment_id' => $record->id, 'matched_at' => now(), 'created_at' => now(), 'updated_at' => now(),
            ]);
        });

        return response()->json(['message' => 'Proof attached to the payment.']);
    }

    /** Remove the proof attached to a payment (wrong file): the file is deleted and the payment waits for proof again. */
    public function unmatch($paymentId)
    {
        $userId = business_owner_id();
        $payment = TenantPayment::whereNotNull('receipt_path')->whereHas('tenant', fn ($q) => $q->where('managed_by', $userId))->findOrFail($paymentId);

        DB::transaction(function () use ($payment, $userId) {
            Storage::disk('public')->delete($payment->receipt_path);
            DB::table('payment_receipt_staging')->where('user_id', $userId)->where('matched_payment_id', $payment->id)->delete();
            $payment->update(['receipt_path' => null]);
        });

        return response()->json(['message' => 'Proof removed. The payment is waiting for proof again.']);
    }

    /**
     * AJAX — Recently matched receipts (last 30 days).
     */
    public function getRecentMatches()
    {
        $userId = business_owner_id();

        $rows = DB::table('payment_receipt_staging as s')
            ->join('tenant_payments as p', 'p.id', '=', 's.matched_payment_id')
            ->join('tenant_management as tm', 'tm.id', '=', 'p.tenant_id')
            ->where('s.user_id', $userId)
            ->tap(fn ($q) => app(\App\Services\Access\PropertyAccess::class)->constrain($q, 'tm.complex_id', ['residential' => 'tm.residential_unit_id', 'commercial' => 'tm.commercial_unit_id']))
            ->where('s.matched', true)
            ->where('s.matched_at', '>=', now()->subDays(30))
            ->orderByDesc('s.matched_at')
            ->select(
                's.id as staged_id',
                's.original_filename',
                's.matched_at',
                'p.id as payment_id',
                'p.payment_date',
                'p.amount_paid',
                'p.payment_method',
                'p.transaction_reference',
                'tm.tenancy_ref',
                'tm.currency'
            )
            ->get()
            ->map(function ($r) {
                return [
                    'staged_id'             => $r->staged_id,
                    'original_filename'     => $r->original_filename,
                    'matched_at'            => \Carbon\Carbon::parse($r->matched_at)->format('d M Y H:i'),
                    'payment_id'            => $r->payment_id,
                    'payment_date'          => \Carbon\Carbon::parse($r->payment_date)->format('d M Y'),
                    'amount'                => money($r->amount_paid, $r->currency),
                    'payment_method'        => ucfirst(str_replace('_', ' ', (string) $r->payment_method)),
                    'transaction_reference' => $r->transaction_reference ?? '—',
                    'tenancy_ref'           => $r->tenancy_ref,
                ];
            });

        return response()->json(['data' => $rows]);
    }
}
