<?php

namespace App\Services\Tenancy;

use Illuminate\Support\Facades\DB;

/**
 * Reading an uploaded import file (Tenants → Import data): the fields each kind of file has, matching the file's
 * columns to them by name, and staging the rows for review (BulkUploadService). Nothing is created here: rows wait
 * on the Import data page until they are imported.
 */
class ImportFile
{
    public const KINDS = [
        'tenants' => ['label' => 'Tenants and their tenancies', 'about' => 'One row per tenancy that already exists: the tenant, property and unit, rent, start date, deposit held and what they owe today.'],
        'payments' => ['label' => 'Payments received', 'about' => 'One row per payment: the tenancy, date, amount and method. Each payment settles the oldest unpaid invoice first.'],
        'notices' => ['label' => 'Notices already given', 'about' => 'One row per notice given outside Erty, kept on the tenancy for the record.'],
    ];

    /** kind => field => [label, required, aliases]. The field keys are the example files' column names, except where noted. */
    public const FIELDS = [
        'tenants' => [
            'tenant_type' => ['Tenant type', false, ['type']],
            'tenant_name' => ['Tenant name', false, ['name', 'full_name', 'tenant']],
            'tenant_email' => ['Tenant e-mail', false, ['email', 'e_mail', 'email_address']],
            'tenant_phone' => ['Tenant phone', false, ['phone', 'phone_number', 'mobile', 'telephone']],
            'tenant_id_number' => ['ID or passport number', false, ['id_number', 'national_id', 'id', 'passport']],
            'business_name' => ['Business name', false, ['company', 'company_name']],
            'business_registration' => ['Registration number', false, ['registration', 'registration_number']],
            'business_contact_person' => ['Contact person', false, ['contact_person']],
            'business_email' => ['Business e-mail', false, ['company_email']],
            'business_phone' => ['Business phone', false, ['company_phone']],
            'property' => ['Property', true, ['property_name', 'complex', 'building', 'estate']],
            'unit_number' => ['Unit', true, ['unit', 'unit_no', 'house_number', 'house_no', 'apartment']],
            'occupied_sq_area' => ['Area taken (sq ft)', false, ['area', 'sq_ft', 'square_feet']],
            'monthly_rent' => ['Rent a month', true, ['rent', 'monthly_payment', 'rent_amount']],
            'payment_frequency' => ['Billed', false, ['frequency', 'payment_interval', 'billing_frequency']],
            'start_date' => ['Start date', true, ['move_in_date', 'lease_start', 'start', 'tenancy_start']],
            'end_date' => ['End date', false, ['lease_end', 'end', 'tenancy_end']],
            'deposit' => ['Deposit', false, ['security_deposit', 'deposit_amount']],
            'deposit_held' => ['Deposit held', false, ['deposit_paid']],
            'balance_owed' => ['Balance owed today', false, ['balance', 'arrears', 'amount_owed', 'opening_balance']],
            'currency' => ['Currency', false, []],
            'service_charge_per_sq_ft' => ['Service charge per sq ft', false, ['service_charge']],
            'emergency_contact_name' => ['Emergency contact', false, ['emergency_contact']],
            'emergency_contact_phone' => ['Emergency contact phone', false, ['emergency_phone']],
            'notes' => ['Notes', false, ['comments', 'remarks']],
        ],
        'payments' => [
            'tenancy_ref' => ['Tenancy reference', false, ['tenancy', 'tenancy_reference']],
            'tenant_profile_ref' => ['Tenant reference', false, ['tenant_ref', 'tenant_reference']],
            'tenant_email' => ['Tenant e-mail', false, ['email']],
            'payment_date' => ['Payment date', true, ['date', 'paid_on', 'paid_date', 'value_date', 'transaction_date', 'completion_time']],
            'amount_paid' => ['Amount', true, ['amount', 'paid', 'payment_amount', 'credit', 'paid_in', 'credit_amount']],
            'payment_method' => ['Payment method', true, ['method', 'payment_type', 'mode', 'channel']],
            'transaction_reference' => ['Transaction reference', false, ['reference', 'ref', 'transaction_ref', 'mpesa_code', 'receipt_no', 'receipt_number', 'transaction_id']],
            'invoice_id' => ['Invoice to pay first', false, ['invoice_number', 'invoice']],
            'cleared' => ['Cleared', false, ['has_cleared', 'confirmed']],
            'payment_notes' => ['Notes', false, ['notes', 'comments', 'remarks']],
        ],
        'notices' => [
            'tenancy_ref' => ['Tenancy reference', false, ['tenancy', 'tenancy_reference']],
            'tenant_profile_ref' => ['Tenant reference', false, ['tenant_ref', 'tenant_reference']],
            'tenant_email' => ['Tenant e-mail', false, ['email']],
            'notice_type' => ['Notice type', true, ['type']],
            'notice_date' => ['Notice date', true, ['date', 'given_on']],
            'effective_date' => ['Takes effect', true, ['effective', 'effective_on', 'move_out_date']],
            'notice_subject' => ['Subject', false, ['subject', 'title']],
            'notice_details' => ['Details', false, ['details', 'description', 'notes']],
            'notice_period' => ['Notice period (days)', false, ['period', 'days']],
            'delivery_methods' => ['Given by', false, ['delivery', 'delivery_method', 'given_by']],
        ],
    ];

    /** Kinds whose rows also need one way of finding the tenant. */
    public const IDENTIFIERS = ['tenancy_ref', 'tenant_profile_ref', 'tenant_email'];

    public function __construct(private BulkUploadService $staging)
    {
    }

    /** @return array{headers: string[], rows: array<int, string[]>} */
    public function read(string $path): array
    {
        $handle = fopen($path, 'r');
        $headers = array_map(fn ($h) => trim(preg_replace('/^\xEF\xBB\xBF/', '', (string) $h)), fgetcsv($handle) ?: []);
        $rows = [];
        while (($row = fgetcsv($handle)) !== false) {
            if (array_filter($row, fn ($v) => trim((string) $v) !== '')) {
                $rows[] = $row;
            }
        }
        fclose($handle);

        return ['headers' => $headers, 'rows' => $rows];
    }

    /** field => column index, matched by the column's name: the field's own name first, then its other names. */
    public function match(string $kind, array $headers): array
    {
        $normal = array_map(fn ($h) => self::normalise($h), $headers);
        $mapping = [];
        foreach ([true, false] as $exactOnly) {
            foreach (self::FIELDS[$kind] as $field => [, , $aliases]) {
                if (isset($mapping[$field])) {
                    continue;
                }
                foreach ($exactOnly ? [$field] : $aliases as $name) {
                    $index = array_search(self::normalise($name), $normal, true);
                    if ($index !== false && !in_array($index, $mapping, true)) {
                        $mapping[$field] = $index;
                        break;
                    }
                }
            }
        }

        return $mapping;
    }

    /** What a mapping still lacks before the rows can be read. */
    public function missing(string $kind, array $mapping): array
    {
        $missing = collect(self::FIELDS[$kind])->filter(fn ($f, $key) => $f[1] && !isset($mapping[$key]))->map(fn ($f) => $f[0])->values()->all();
        if ($kind !== 'tenants' && !array_intersect(self::IDENTIFIERS, array_keys($mapping))) {
            $missing[] = 'a tenancy reference, tenant reference or tenant e-mail';
        }

        return $missing;
    }

    /** Stage the rows for review. @return array{batch: string, rows: int} */
    public function stage(string $kind, array $rows, array $mapping, int $ownerId): array
    {
        $batch = 'BATCH_' . strtoupper($kind) . '_' . now()->format('YmdHis') . '_' . $ownerId . '_' . substr(bin2hex(random_bytes(3)), 0, 6);
        $results = $this->staging->storeBulkDataInTempTable($kind, $rows, collect($mapping)->map(fn ($i) => ['columnIndex' => $i])->all(), $batch, $ownerId);
        DB::table('bulk_upload_batches')->insert([
            'batch_id' => $batch, 'user_id' => $ownerId, 'upload_type' => $kind, 'status' => 'completed',
            'successful_records' => $results['successful'], 'failed_records' => $results['failed'],
            'total_records' => $results['successful'] + $results['failed'], 'completed_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);

        return ['batch' => $batch, 'rows' => count($rows)];
    }

    public static function normalise(string $name): string
    {
        return trim(preg_replace('/[^a-z0-9]+/', '_', strtolower(trim($name))), '_');
    }
}
