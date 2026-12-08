<?php

namespace App\Domain\Administration\Services;

use App\Domain\Identity\Services\AuthorizationService;
use App\Models\User;
use App\Shared\Exceptions\BusinessRuleException;
use App\Shared\Services\OperationsAudit;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Supporting files for parties and transactions (FR-ADM-02, FR-ADM-07, NFR-13).
 *
 * - Access follows the parent record: its module's view permission to read, its manage permission to add or
 *   remove, and the parent's location scope where it has one.
 * - Files live on the private disk outside the web root and are only served through an authorised download.
 * - Removing an attachment hides it with a recorded reason; it never touches the parent transaction.
 */
final class AttachmentService
{
    private const DISK = 'local';

    /**
     * Parent record types: table, label, view permission, manage permissions (any of), and how to find its location.
     *
     * @var array<string, array{table: string, label: string, view: string, manage: list<string>, location: string|null}>
     */
    public const PARENTS = [
        'party' => ['table' => 'parties', 'label' => 'Customer or supplier', 'view' => 'parties.view',
            'manage' => ['parties.customers.manage', 'parties.suppliers.manage'], 'location' => null],
        'sales_order' => ['table' => 'sales_orders', 'label' => 'Sales order', 'view' => 'sales.view',
            'manage' => ['sales.orders.manage'], 'location' => 'location_id'],
        'sales_invoice' => ['table' => 'sales_invoices', 'label' => 'Sales invoice', 'view' => 'sales.view',
            'manage' => ['sales.invoices.post', 'sales.orders.manage'], 'location' => 'location_id'],
        'customer_payment' => ['table' => 'customer_payments', 'label' => 'Customer payment', 'view' => 'payments.view',
            'manage' => ['payments.customer.create', 'payments.customer.allocate'], 'location' => 'location_id'],
        'customer_return' => ['table' => 'customer_returns', 'label' => 'Customer return', 'view' => 'returns.view',
            'manage' => ['returns.manage', 'returns.receive'], 'location' => 'invoice'],
        'goods_receipt' => ['table' => 'goods_receipts', 'label' => 'Goods receipt', 'view' => 'purchasing.view',
            'manage' => ['purchasing.receipts.create'], 'location' => 'destination_location_id'],
        'stock_count' => ['table' => 'stock_counts', 'label' => 'Stock count', 'view' => 'inventory.view',
            'manage' => ['inventory.counts.manage'], 'location' => 'location_id'],
        'cash_session' => ['table' => 'cash_sessions', 'label' => 'Cash session', 'view' => 'sessions.view',
            'manage' => ['sessions.close', 'sessions.reconcile'], 'location' => 'register'],
    ];

    public function __construct(
        private readonly AuthorizationService $authorization,
        private readonly OperationsAudit $audit,
    ) {}

    /** @return array{max_kb: int, types: list<string>} */
    public function limits(): array
    {
        $settings = DB::table('business_settings')->where('id', 1)->first(['attachment_max_kb', 'attachment_types']);
        $types = collect(explode(',', (string) ($settings->attachment_types ?? 'pdf,jpg,jpeg,png')))
            ->map(fn (string $type): string => strtolower(trim($type)))->filter()->unique()->values()->all();

        return ['max_kb' => (int) ($settings->attachment_max_kb ?? 10240), 'types' => $types];
    }

    public function canView(User $user, string $type, int $id): bool
    {
        return $this->allowed($user, $type, $id, [self::PARENTS[$type]['view'] ?? '']);
    }

    public function canManage(User $user, string $type, int $id): bool
    {
        return $this->allowed($user, $type, $id, self::PARENTS[$type]['manage'] ?? []);
    }

    public function forParent(string $type, int $id): Collection
    {
        return DB::table('attachments as file')->join('users as uploader', 'uploader.id', '=', 'file.uploaded_by')
            ->leftJoin('users as remover', 'remover.id', '=', 'file.removed_by')
            ->where('file.parent_type', $type)->where('file.parent_id', $id)
            ->orderBy('file.removed_at')->orderByDesc('file.id')
            ->get(['file.*', 'uploader.name as uploaded_by_name', 'remover.name as removed_by_name']);
    }

    public function store(User $actor, string $type, int $id, UploadedFile $file, ?string $description): int
    {
        $this->assertParent($type, $id);
        if (! $this->canManage($actor, $type, $id)) {
            abort(403);
        }
        $limits = $this->limits();
        $extension = strtolower($file->getClientOriginalExtension());
        $sniffed = strtolower((string) $file->guessExtension());
        $equivalent = ['jpeg' => 'jpg', 'txt' => 'csv'];
        $allowed = fn (string $ext): bool => in_array($ext, $limits['types'], true)
            || (isset($equivalent[$ext]) && in_array($equivalent[$ext], $limits['types'], true));
        if ($extension === '' || ! $allowed($extension) || $sniffed === '' || ! $allowed($sniffed)) {
            throw new BusinessRuleException('This file type is not allowed. Allowed types: '.implode(', ', $limits['types']).'.', 'attachment_type_not_allowed');
        }
        if ($file->getSize() > $limits['max_kb'] * 1024) {
            throw new BusinessRuleException('This file is larger than the '.number_format($limits['max_kb']).' KB limit.', 'attachment_too_large');
        }

        $path = $file->storeAs("attachments/{$type}/{$id}", Str::uuid().'.'.$sniffed, ['disk' => self::DISK]);
        $attachmentId = DB::table('attachments')->insertGetId([
            'parent_type' => $type, 'parent_id' => $id, 'disk' => self::DISK, 'path' => $path,
            'original_name' => Str::limit(basename($file->getClientOriginalName()), 250, ''), 'extension' => $sniffed,
            'mime_type' => $file->getMimeType() ?? 'application/octet-stream', 'bytes' => $file->getSize(),
            'sha256' => hash_file('sha256', $file->getRealPath()), 'description' => $description !== null ? trim($description) : null,
            'uploaded_by' => $actor->id, 'created_at' => now(),
        ]);
        $this->audit->record($actor->id, 'ADM', 'attachment_added', $type, $id, [
            'attachment_id' => $attachmentId, 'file' => basename($file->getClientOriginalName()), 'bytes' => $file->getSize(),
        ]);

        return $attachmentId;
    }

    public function find(int $attachmentId): object
    {
        $attachment = DB::table('attachments')->where('id', $attachmentId)->first();
        abort_if($attachment === null, 404);

        return $attachment;
    }

    /** FR-ADM-07: removal hides the file with a reason; the parent transaction and its postings are untouched. */
    public function remove(User $actor, int $attachmentId, string $reason): void
    {
        if (trim($reason) === '') {
            throw new BusinessRuleException('Record why the attachment is being removed.', 'attachment_reason_required');
        }
        DB::transaction(function () use ($actor, $attachmentId, $reason): void {
            $attachment = DB::table('attachments')->where('id', $attachmentId)->lockForUpdate()->first();
            abort_if($attachment === null, 404);
            if (! $this->canManage($actor, $attachment->parent_type, (int) $attachment->parent_id)) {
                abort(403);
            }
            if ($attachment->removed_at !== null) {
                throw new BusinessRuleException('This attachment has already been removed.', 'attachment_already_removed');
            }
            DB::table('attachments')->where('id', $attachmentId)->update([
                'removed_by' => $actor->id, 'removed_at' => now(), 'removal_reason' => trim($reason),
            ]);
            $this->audit->record($actor->id, 'ADM', 'attachment_removed', $attachment->parent_type, (int) $attachment->parent_id, [
                'attachment_id' => $attachmentId, 'file' => $attachment->original_name, 'reason' => trim($reason),
            ]);
        });
    }

    public function exists(object $attachment): bool
    {
        return Storage::disk($attachment->disk)->exists($attachment->path);
    }

    public function parentUrl(string $type, int $id): ?string
    {
        return match ($type) {
            'party' => route('parties.index', ['party' => $id]),
            'sales_order' => route('sales.orders.show', $id),
            'sales_invoice' => route('sales.invoices.show', $id),
            'customer_payment' => route('payments.show', $id),
            'customer_return' => route('returns.show', $id),
            'goods_receipt' => route('purchasing.index'),
            'stock_count' => route('inventory.counts.show', $id),
            'cash_session' => route('sessions.show', $id),
            default => null,
        };
    }

    private function assertParent(string $type, int $id): void
    {
        if (! isset(self::PARENTS[$type]) || ! DB::table(self::PARENTS[$type]['table'])->where('id', $id)->exists()) {
            abort(404);
        }
    }

    /** @param list<string> $permissions */
    private function allowed(User $user, string $type, int $id, array $permissions): bool
    {
        if (! isset(self::PARENTS[$type])) {
            return false;
        }
        $location = $this->location($type, $id);
        foreach ($permissions as $permission) {
            if ($permission !== '' && $this->authorization->allows($user, $permission, $location)) {
                return true;
            }
        }

        return false;
    }

    private function location(string $type, int $id): ?int
    {
        $parent = self::PARENTS[$type];
        $location = match ($parent['location']) {
            null => null,
            'invoice' => DB::table('customer_returns as return')->join('sales_invoices as invoice', 'invoice.id', '=', 'return.sales_invoice_id')
                ->where('return.id', $id)->value('invoice.location_id'),
            'register' => DB::table('cash_sessions as session')->join('registers as register', 'register.id', '=', 'session.register_id')
                ->where('session.id', $id)->value('register.location_id'),
            default => DB::table($parent['table'])->where('id', $id)->value($parent['location']),
        };

        return $location === null ? null : (int) $location;
    }
}
