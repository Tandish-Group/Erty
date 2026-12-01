@extends('pages.business.layouts.app')

@section('content')
@include('pages.business.tenant.partials.header', ['title' => 'Payment reconciliation'])

<div class="content d-flex flex-column flex-column-fluid tenant-workspace tenant-reconciliation" id="kt_content">
    <div class="container-xxl" id="kt_content_container">
        <header class="tenant-page-heading">
            <div>
                <span class="tenant-eyebrow">Tenant workspace</span>
                <h1>Payment reconciliation</h1>
                <p>Attach proof of payment (a receipt photo or PDF) to the payments you recorded. Find the payment below and choose <strong>Attach proof</strong>.</p>
            </div>
            <div class="tenant-heading-actions"><a href="/tenant_management" class="btn btn-light">← Back to tenant dashboard</a></div>
        </header>

        <div class="tenant-metrics recon-metrics" aria-label="Reconciliation totals">
            <div><span>Payments without proof</span><strong id="stat-unmatched-payments">{{ number_format($unmatchedPaymentsCount) }}</strong><small>Recorded payments with no receipt attached</small></div>
            <div><span>Proof attached in the last 30 days</span><strong id="stat-recent-matches">{{ number_format($recentMatchesCount) }}</strong><small>Receipts attached to payments</small></div>
        </div>

        @if(can_open('/tenant_management/bulk-upload/template/payments') && !app(\App\Services\Access\PropertyAccess::class)->restricted())
            <div class="recon-import">
                <i class="fas fa-file-csv" aria-hidden="true"></i>
                <div>
                    <strong>Payments not recorded yet?</strong>
                    <span>Record many at once from a spreadsheet, such as a bank or M-Pesa statement: one row per payment with the tenancy reference, date, amount and method. Each payment settles the tenant's oldest unpaid invoice first. Then attach the receipts here.</span>
                </div>
                <div class="recon-import-actions">
                    <a href="/tenant_management/bulk-upload/template/payments" class="btn btn-sm btn-light"><i class="fas fa-download me-1" aria-hidden="true"></i>Example file (CSV)</a>
                    <a href="/tenant_management/bulk-upload/mapping?kind=payments#upload" class="btn btn-sm btn-primary"><i class="fas fa-upload me-1" aria-hidden="true"></i>Import payments</a>
                </div>
            </div>
        @endif

        <section class="tenant-panel tenant-panel--padded recon-payments mb-6" aria-labelledby="recon-payments-heading">
            <div class="recon-step-heading">
                <div><h2 id="recon-payments-heading">Payments without proof</h2><p>Newest first. JPG, PNG or PDF up to 5 MB.</p></div>
            </div>

            <form class="recon-filters" id="recon-filters" role="search">
                <div>
                    <label for="filter-tenant-search">Tenant or reference</label>
                    <input type="search" id="filter-tenant-search" class="form-control" placeholder="Name, tenancy ref or transaction ref" autocomplete="off">
                </div>
                <div>
                    <label for="filter-date-from">Paid from</label>
                    <input type="date" id="filter-date-from" class="form-control">
                </div>
                <div>
                    <label for="filter-date-to">Paid to</label>
                    <input type="date" id="filter-date-to" class="form-control">
                </div>
                <div class="recon-filter-actions">
                    <button type="submit" class="btn btn-light-primary">Filter</button>
                    <button type="button" class="btn btn-link d-none" id="btn-reset-filters">Reset</button>
                </div>
            </form>

            <div class="tenant-table-scroll" role="region" aria-label="Payments without proof" tabindex="0">
                <table class="table ws-table" id="unmatched-payments-table">
                    <thead>
                        <tr><th>Paid on</th><th>Tenant</th><th>Invoice</th><th>Method &amp; reference</th><th class="text-end">Amount</th><th class="text-end"><span class="visually-hidden">Proof</span></th></tr>
                    </thead>
                    <tbody id="unmatched-payments-tbody">
                        <tr><td colspan="6" class="recon-loading"><span class="spinner-border spinner-border-sm" role="status"></span> Loading payments…</td></tr>
                    </tbody>
                </table>
            </div>
            <input type="file" id="receipt-file-input" accept=".jpg,.jpeg,.png,.pdf" hidden aria-hidden="true">
            <nav class="recon-pager d-none" id="payments-pager" aria-label="Payment pages">
                <span id="payments-range"></span>
                <div>
                    <button type="button" class="btn btn-sm btn-light" id="payments-prev">Previous</button>
                    <button type="button" class="btn btn-sm btn-light" id="payments-next">Next</button>
                </div>
            </nav>
        </section>

        <section class="tenant-panel recon-recent">
            <button class="recon-recent-toggle" type="button" data-bs-toggle="collapse" data-bs-target="#recent-matches-body" aria-expanded="false" aria-controls="recent-matches-body">
                <span><strong>Recently attached</strong><small>Proof attached in the last 30 days. Remove one that was attached to the wrong payment.</small></span>
                <i class="fas fa-chevron-down" aria-hidden="true"></i>
            </button>
            <div class="collapse" id="recent-matches-body">
                <div class="tenant-table-scroll">
                    <table class="table ws-table" id="recent-matches-table">
                        <thead><tr><th>Attached</th><th>File</th><th>Tenancy</th><th>Paid on</th><th>Method &amp; reference</th><th class="text-end">Amount</th><th><span class="visually-hidden">Actions</span></th></tr></thead>
                        <tbody id="recent-matches-tbody"><tr><td colspan="7" class="recon-loading"><span class="spinner-border spinner-border-sm" role="status"></span> Loading…</td></tr></tbody>
                    </table>
                </div>
            </div>
        </section>
    </div>
</div>
@endsection
