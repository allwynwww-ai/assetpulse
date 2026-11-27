<?php

namespace App\Services;

use App\Enums\Role;
use App\Models\ApprovalRequest;
use App\Models\ApprovalRule;
use App\Models\ApprovalStep;
use App\Models\Asset;
use App\Models\AssetCategory;
use App\Models\AssetDisposal;
use App\Models\AssetTransfer;
use App\Models\User;
use App\Services\Alerts\Notifier;
use App\Support\Tenant;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Maker-checker approvals for asset additions, transfers and disposals.
 *
 *  - A company's rule (per action) sets an amount threshold and 1–2 levels, each mapped to a role.
 *    A level's role is the minimum: a Company Admin may approve an Asset Manager level.
 *  - The maker can never approve their own request, and one person cannot approve both levels.
 *  - Nothing happens to the register until the final approval; then the action is applied in a
 *    transaction with the same business checks as a direct posting (period locks, dates, …).
 */
class ApprovalService
{
    public const RANK = ['viewer' => 0, 'asset_manager' => 1, 'company_admin' => 2];

    /** Id of the request being applied – lets its own pending row pass the "no pending request" check. */
    public static ?int $applying = null;

    public function __construct(private Notifier $notifier) {}

    public static function rule(string $action): ?ApprovalRule
    {
        return ApprovalRule::where('action', $action)->first();
    }

    /** Levels (roles) required for an action/amount; [] when no approval is needed. */
    public function levels(string $action, float $amount): array
    {
        return self::rule($action)?->levelsFor($amount) ?? [];
    }

    public static function assertNoPendingRequest(Asset $asset): void
    {
        $pending = ApprovalRequest::where('asset_id', $asset->id)->where('status', 'pending')
            ->when(self::$applying, fn ($q) => $q->whereKeyNot(self::$applying))->first();
        if ($pending) {
            throw ValidationException::withMessages(['asset_id' => "{$asset->asset_code} already has a pending {$pending->action_label} request ({$pending->request_number}). Approve, reject or cancel it first."]);
        }
    }

    public static function pendingFor(Asset $asset): ?ApprovalRequest
    {
        return ApprovalRequest::where('asset_id', $asset->id)->where('status', 'pending')->latest('id')->first();
    }

    /** Company users (other than the maker / earlier approvers) who may decide at a level. */
    public function eligibleApprovers(string $role, array $excludeIds = []): Collection
    {
        $min = self::RANK[$role] ?? 99;

        return User::where('company_id', Tenant::id() ?? 0)->whereNotIn('id', $excludeIds)->get()
            ->filter(fn (User $u) => (self::RANK[$u->role->value] ?? -1) >= $min)->values();
    }

    public function canDecide(User $user, ApprovalRequest $r): bool
    {
        if ($r->status !== 'pending' || $user->id === $r->maker_id || $user->company_id !== $r->company_id) {
            return false;
        }
        if ($r->steps->contains(fn ($s) => $s->user_id === $user->id && $s->decision === 'approved')) {
            return false; // already approved an earlier level
        }

        if ((self::RANK[$user->role->value] ?? -1) < (self::RANK[$r->current_role] ?? 99)) {
            return false;
        }

        return ! $this->wouldBlockLaterLevel($user, $r);
    }

    /** True when this user deciding now would leave a later level with nobody eligible to approve it. */
    public function wouldBlockLaterLevel(User $user, ApprovalRequest $r): bool
    {
        $levels = $r->rule_snapshot['levels'] ?? [];
        $exclude = $r->steps->where('decision', 'approved')->pluck('user_id')->push($r->maker_id, $user->id)->all();
        for ($i = $r->current_level; $i < count($levels); $i++) {
            if ($this->eligibleApprovers($levels[$i], $exclude)->isEmpty()) {
                return true;
            }
        }

        return false;
    }

    /** Create a pending request. $payload is what apply() needs; nothing touches the register yet. */
    public function submit(string $action, float $amount, array $payload, string $summary, ?Asset $asset = null, ?User $maker = null, ?string $comment = null): ApprovalRequest
    {
        $maker ??= Auth::user();
        $levels = $this->levels($action, $amount);
        abort_if(! $levels, 500, 'No approval rule applies.');

        // Refuse a request nobody could ever approve
        $l1 = $this->eligibleApprovers($levels[0], [$maker->id]);
        $l2 = isset($levels[1]) ? $this->eligibleApprovers($levels[1], [$maker->id]) : null;
        if ($l1->isEmpty() || ($l2 !== null && ($l2->isEmpty() || $l1->merge($l2)->pluck('id')->unique()->count() < 2))) {
            throw ValidationException::withMessages(['approval' => 'This needs approval, but no other user can approve it ('.collect($levels)->map(fn ($r) => Role::from($r)->label())->implode(' then ').'). Add another user with that role or change the approval rule.']);
        }

        return DB::transaction(function () use ($action, $amount, $payload, $summary, $asset, $maker, $levels, $comment) {
            $r = ApprovalRequest::create([
                'request_number' => DocumentNumber::next(ApprovalRequest::class, 'request_number', 'APR', now()),
                'action' => $action, 'status' => 'pending', 'asset_id' => $asset?->id, 'amount' => round($amount, 2),
                'summary' => mb_substr($summary, 0, 500), 'payload' => $payload,
                'rule_snapshot' => ['levels' => $levels, 'rule' => self::rule($action)?->only(['min_amount', 'level1_role', 'level2_role', 'level2_min_amount'])],
                'levels_required' => count($levels), 'current_level' => 1, 'maker_id' => $maker->id, 'maker_comment' => $comment,
            ]);
            $this->notifyApprovers($r);

            return $r;
        });
    }

    public function approve(ApprovalRequest $r, User $user, ?string $comment = null): ApprovalRequest
    {
        $r->loadMissing('steps');
        if (! $this->canDecide($user, $r)) {
            throw ValidationException::withMessages(['approval' => $user->id === $r->maker_id ? 'You raised this request – someone else has to approve it.' : 'You cannot approve this request at its current level.']);
        }

        return DB::transaction(function () use ($r, $user, $comment) {
            $r = ApprovalRequest::whereKey($r->id)->lockForUpdate()->firstOrFail();
            if ($r->status !== 'pending') {
                throw ValidationException::withMessages(['approval' => 'This request is already '.$r->status.'.']);
            }
            ApprovalStep::create(['approval_request_id' => $r->id, 'level' => $r->current_level, 'role' => $r->current_role, 'decision' => 'approved',
                'user_id' => $user->id, 'user_name' => $user->name, 'comment' => $comment, 'decided_at' => now()]);

            if ($r->current_level < $r->levels_required) {
                $r->update(['current_level' => $r->current_level + 1]);
                $this->notifyApprovers($r->fresh('steps'));

                return $r;
            }

            $result = $this->apply($r);
            $r->update(['status' => 'approved', 'decided_at' => now(), 'result_type' => $result::class, 'result_id' => $result->getKey()]);
            $this->notifier->notify('approvals', "Approved: {$r->request_number} – {$r->action_label}", [$r->summary, "Approved by {$user->name}".($comment ? ": “{$comment}”" : '.'), 'The change has been applied.'],
                route('approvals.show', $r), users: User::whereKey($r->maker_id)->get(), actionLabel: 'View request');

            return $r;
        });
    }

    public function reject(ApprovalRequest $r, User $user, string $comment): ApprovalRequest
    {
        $r->loadMissing('steps');
        if (! $this->canDecide($user, $r)) {
            throw ValidationException::withMessages(['approval' => 'You cannot reject this request.']);
        }

        return DB::transaction(function () use ($r, $user, $comment) {
            ApprovalStep::create(['approval_request_id' => $r->id, 'level' => $r->current_level, 'role' => $r->current_role, 'decision' => 'rejected',
                'user_id' => $user->id, 'user_name' => $user->name, 'comment' => $comment, 'decided_at' => now()]);
            $r->update(['status' => 'rejected', 'decided_at' => now()]);
            $this->notifier->notify('approvals', "Rejected: {$r->request_number} – {$r->action_label}", [$r->summary, "Rejected by {$user->name}: “{$comment}”", 'Nothing was changed.'],
                route('approvals.show', $r), users: User::whereKey($r->maker_id)->get(), actionLabel: 'View request');

            return $r;
        });
    }

    public function cancel(ApprovalRequest $r, User $user): ApprovalRequest
    {
        if ($r->status !== 'pending' || ($user->id !== $r->maker_id && ! $user->canManageMasters())) {
            throw ValidationException::withMessages(['approval' => 'Only the maker (or a company admin) can cancel a pending request.']);
        }
        $r->update(['status' => 'cancelled', 'decided_at' => now()]);

        return $r;
    }

    /** Carry out the approved action. Runs inside the approve() transaction. */
    protected function apply(ApprovalRequest $r)
    {
        self::$applying = $r->id;
        try {
            $p = $r->payload;
            switch ($r->action) {
                case 'asset_addition':
                    $category = AssetCategory::findOrFail($p['asset_category_id']);
                    if (! empty($p['asset_code']) && Asset::withTrashed()->where('asset_code', $p['asset_code'])->exists()) {
                        throw ValidationException::withMessages(['approval' => "Asset code {$p['asset_code']} has been used since the request was raised."]);
                    }
                    $p['asset_code'] = ($p['asset_code'] ?? null) ?: app(AssetCodeGenerator::class)->next($category);
                    $asset = new Asset($p);
                    $asset->created_by = $r->maker_id;
                    $asset->updated_by = Auth::id();
                    $asset->save();
                    $r->asset_id = $asset->id;

                    return $asset;
                case 'transfer':
                    $t = app(TransferService::class)->transfer(Asset::findOrFail($r->asset_id), $p);
                    $t->forceFill(['requested_by' => $r->maker_id])->save();

                    return $t;
                case 'disposal':
                    $d = app(DisposalService::class)->dispose(Asset::findOrFail($r->asset_id), $p);
                    $d->forceFill(['created_by' => $r->maker_id])->save();

                    return $d;
            }
            throw new \LogicException('Unknown approval action '.$r->action);
        } finally {
            self::$applying = null;
        }
    }

    private function notifyApprovers(ApprovalRequest $r): void
    {
        $r->loadMissing('steps', 'maker');
        $exclude = $r->steps->where('decision', 'approved')->pluck('user_id')->push($r->maker_id)->all();
        $users = $this->eligibleApprovers($r->current_role, $exclude);
        $this->notifier->notify('approvals', "Approval needed: {$r->request_number} – {$r->action_label}",
            [$r->summary, 'Amount: '.inr((float) $r->amount).' · Level '.$r->current_level.' of '.$r->levels_required.' · raised by '.($r->maker?->name ?? 'someone').'.', $r->maker_comment ? "Note: “{$r->maker_comment}”" : ''],
            route('approvals.show', $r), users: $users, actionLabel: 'Review and approve');
    }

    /** Pending requests the given user can decide on now. */
    public function inboxFor(User $user)
    {
        return ApprovalRequest::with(['steps', 'maker:id,name', 'asset:id,asset_code,name'])->where('status', 'pending')->where('maker_id', '!=', $user->id)
            ->orderBy('created_at')->get()->filter(fn ($r) => $this->canDecide($user, $r))->values();
    }
}
