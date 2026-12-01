/**
 * Payment reconciliation: attach proof of payment (a receipt photo or PDF) to a recorded tenant payment, straight
 * from its row, and remove proof attached to the wrong payment.
 * Depends on window.RECONCILIATION_URLS and window.CSRF_TOKEN (layouts/scripts/scripts.blade.php).
 */
(function ($) {
    'use strict';

    const URLS = window.RECONCILIATION_URLS || {};
    const CSRF = window.CSRF_TOKEN || $('meta[name="csrf-token"]').attr('content');
    const MAX_BYTES = 5 * 1024 * 1024;
    const state = { page: 1, filters: {}, attachTo: null };

    const esc = (value) => String(value ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));

    function toast(message, icon) {
        Swal.fire({ toast: true, position: 'top-end', icon: icon || 'success', title: message, showConfirmButton: false, timer: 3000, timerProgressBar: true });
    }

    function errorMessage(xhr, fallback) {
        const errors = xhr.responseJSON && xhr.responseJSON.errors;
        if (errors) return Object.values(errors).flat().join(' ');
        return (xhr.responseJSON && xhr.responseJSON.message) || fallback;
    }

    /* ── Payments without proof ───────────────────────────────────────── */

    function loadPayments(page) {
        state.page = page || 1;
        const tbody = $('#unmatched-payments-tbody');
        tbody.html('<tr><td colspan="6" class="recon-loading"><span class="spinner-border spinner-border-sm" role="status"></span> Loading payments…</td></tr>');

        $.get(URLS.unmatched_payments, $.extend({ page: state.page }, state.filters))
            .done(function (res) {
                const rows = res.data || [];
                const meta = res.meta || { total: rows.length, page: 1, last_page: 1 };
                const filtered = Object.values(state.filters).some(Boolean);
                if (!filtered) $('#stat-unmatched-payments').text(meta.total.toLocaleString());

                if (!rows.length) {
                    tbody.html('<tr><td colspan="6" class="recon-empty"><i class="fas fa-check-circle" aria-hidden="true"></i>'
                        + (filtered ? 'No payments match these filters.' : 'Every recorded payment has proof attached.') + '</td></tr>');
                    $('#payments-pager').addClass('d-none');
                    return;
                }

                tbody.html(rows.map(function (p) {
                    const label = p.tenant_name + ', ' + p.amount + ' on ' + p.payment_date;
                    return '<tr>'
                        + '<td class="text-nowrap">' + esc(p.payment_date) + '</td>'
                        + '<td><strong>' + esc(p.tenant_name) + '</strong><small>' + esc(p.tenancy_ref) + '</small></td>'
                        + '<td>' + (p.invoice_number ? esc(p.invoice_number) : '<span class="text-muted">Not linked</span>') + '</td>'
                        + '<td>' + esc(p.payment_method) + (p.transaction_reference ? '<small>' + esc(p.transaction_reference) + '</small>' : '') + '</td>'
                        + '<td class="text-end recon-amount">' + esc(p.amount) + '</td>'
                        + '<td class="text-end"><button type="button" class="btn btn-sm btn-light-primary btn-attach" data-id="' + p.id + '" data-label="' + esc(label) + '">'
                        + '<i class="fas fa-paperclip me-1" aria-hidden="true"></i>Attach proof<span class="visually-hidden"> for ' + esc(label) + '</span></button></td>'
                        + '</tr>';
                }).join(''));

                $('#payments-pager').toggleClass('d-none', meta.last_page <= 1);
                $('#payments-range').text(meta.from + '–' + meta.to + ' of ' + meta.total.toLocaleString());
                $('#payments-prev').prop('disabled', meta.page <= 1);
                $('#payments-next').prop('disabled', meta.page >= meta.last_page);
            })
            .fail(function (xhr) {
                tbody.html('<tr><td colspan="6" class="recon-empty">' + esc(errorMessage(xhr, 'The payments could not be loaded.')) + '</td></tr>');
            });
    }

    function attach(file) {
        const target = state.attachTo;
        state.attachTo = null;
        if (!target || !file) return;
        if (!/\.(jpe?g|png|pdf)$/i.test(file.name)) { toast('Attach a JPG, PNG or PDF file.', 'error'); return; }
        if (file.size > MAX_BYTES) { toast('The file must be 5 MB or smaller.', 'error'); return; }

        const button = $('.btn-attach[data-id="' + target.id + '"]').prop('disabled', true).text('Attaching…');
        const data = new FormData();
        data.append('_token', CSRF);
        data.append('receipt', file);
        $.ajax({ url: URLS.attach.replace('__ID__', target.id), type: 'POST', data: data, processData: false, contentType: false })
            .done(function () {
                toast('Proof attached for ' + target.label + '.');
                loadPayments(state.page);
                loadRecent();
            })
            .fail(function (xhr) {
                button.prop('disabled', false).html('<i class="fas fa-paperclip me-1" aria-hidden="true"></i>Attach proof');
                toast(errorMessage(xhr, 'The proof could not be attached.'), 'error');
            });
    }

    /* ── Recently attached ────────────────────────────────────────────── */

    function loadRecent() {
        $.get(URLS.recent_matches)
            .done(function (res) {
                const rows = res.data || [];
                $('#stat-recent-matches').text(rows.length);
                const tbody = $('#recent-matches-tbody');
                if (!rows.length) {
                    tbody.html('<tr><td colspan="7" class="recon-empty">No proof attached in the last 30 days.</td></tr>');
                    return;
                }
                tbody.html(rows.map(function (r) {
                    return '<tr>'
                        + '<td class="text-nowrap">' + esc(r.matched_at) + '</td>'
                        + '<td><strong>' + esc(r.original_filename) + '</strong></td>'
                        + '<td>' + esc(r.tenancy_ref) + '</td>'
                        + '<td class="text-nowrap">' + esc(r.payment_date) + '</td>'
                        + '<td>' + esc(r.payment_method) + (r.transaction_reference && r.transaction_reference !== '—' ? '<small>' + esc(r.transaction_reference) + '</small>' : '') + '</td>'
                        + '<td class="text-end recon-amount">' + esc(r.amount) + '</td>'
                        + '<td class="text-end"><button type="button" class="btn btn-sm btn-light btn-unmatch" data-payment-id="' + r.payment_id + '">Remove</button></td>'
                        + '</tr>';
                }).join(''));
            })
            .fail(function () { $('#recent-matches-tbody').html('<tr><td colspan="7" class="recon-empty">Recently attached proof could not be loaded.</td></tr>'); });
    }

    function removeProof(paymentId) {
        Swal.fire({
            title: 'Remove this proof?',
            text: 'The file is deleted and the payment waits for proof again.',
            icon: 'warning', showCancelButton: true, confirmButtonText: 'Remove', cancelButtonText: 'Cancel', confirmButtonColor: '#c2453b',
        }).then(function (result) {
            if (!result.isConfirmed) return;
            $.post(URLS.unmatch.replace('__ID__', paymentId), { _token: CSRF })
                .done(function () { toast('Proof removed.'); loadPayments(state.page); loadRecent(); })
                .fail(function (xhr) { toast(errorMessage(xhr, 'The proof could not be removed.'), 'error'); });
        });
    }

    function readFilters() {
        state.filters = {
            tenant_search: $.trim($('#filter-tenant-search').val() || ''),
            date_from: $('#filter-date-from').val() || '',
            date_to: $('#filter-date-to').val() || '',
        };
        $('#btn-reset-filters').toggleClass('d-none', !Object.values(state.filters).some(Boolean));
    }

    /* ── Wiring ───────────────────────────────────────────────────────── */

    $(function () {
        if (!document.getElementById('unmatched-payments-table')) return;

        loadPayments(1);
        loadRecent();

        const input = $('#receipt-file-input');
        $(document).on('click', '.btn-attach', function () {
            state.attachTo = { id: $(this).data('id'), label: $(this).data('label') };
            input.val('').trigger('click');
        });
        input.on('change', function () { attach(this.files[0]); });

        $(document).on('click', '.btn-unmatch', function () { removeProof($(this).data('payment-id')); });

        $('#recon-filters').on('submit', function (e) { e.preventDefault(); readFilters(); loadPayments(1); });
        $('#btn-reset-filters').on('click', function () {
            $('#recon-filters')[0].reset();
            readFilters();
            loadPayments(1);
        });
        $('#payments-prev').on('click', function () { loadPayments(state.page - 1); });
        $('#payments-next').on('click', function () { loadPayments(state.page + 1); });
    });
})(jQuery);
