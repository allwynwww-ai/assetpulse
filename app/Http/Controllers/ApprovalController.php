<?php

namespace App\Http\Controllers;

use App\Enums\Role;
use App\Models\ApprovalRequest;
use App\Models\ApprovalRule;
use App\Services\ApprovalService;
use Illuminate\Http\Request;

class ApprovalController extends Controller
{
    public function __construct(private ApprovalService $svc) {}

    public function index(Request $request)
    {
        $user = $request->user();
        $inbox = $this->svc->inboxFor($user);
        $tab = in_array($request->query('tab'), ['inbox', 'mine', 'all'], true) ? $request->query('tab') : ($inbox->isNotEmpty() ? 'inbox' : 'mine');
        $list = match ($tab) {
            'inbox' => null,
            'mine' => ApprovalRequest::with(['maker:id,name', 'asset:id,asset_code,name'])->where('maker_id', $user->id)->latest('id')->paginate(20)->withQueryString(),
            default => ApprovalRequest::with(['maker:id,name', 'asset:id,asset_code,name'])
                ->when($request->filled('status'), fn ($q) => $q->where('status', $request->status))
                ->when($request->filled('action'), fn ($q) => $q->where('action', $request->action))
                ->latest('id')->paginate(20)->withQueryString(),
        };

        return view('approvals.index', [
            'tab' => $tab, 'inbox' => $inbox, 'list' => $list,
            'counts' => ['inbox' => $inbox->count(), 'mine' => ApprovalRequest::where('maker_id', $user->id)->where('status', 'pending')->count(), 'all' => ApprovalRequest::where('status', 'pending')->count()],
            'rules' => ApprovalRule::get()->keyBy('action'),
        ]);
    }

    public function show(Request $request, ApprovalRequest $approval)
    {
        $approval->load(['steps.user', 'maker', 'asset.location', 'asset.category']);

        return view('approvals.show', ['r' => $approval, 'canDecide' => $this->svc->canDecide($request->user(), $approval), 'svc' => $this->svc]);
    }

    public function approve(Request $request, ApprovalRequest $approval)
    {
        $data = $request->validate(['comment' => ['nullable', 'string', 'max:1000']]);
        $r = $this->svc->approve($approval, $request->user(), $data['comment'] ?? null);

        return redirect()->route('approvals.show', $r)->with('success', $r->status === 'approved'
            ? "{$r->request_number} approved – the {$r->action_label} has been applied."
            : "Level {$r->steps()->count()} approved. Waiting for level {$r->current_level} (".Role::from($r->current_role)->label().').');
    }

    public function reject(Request $request, ApprovalRequest $approval)
    {
        $data = $request->validate(['comment' => ['required', 'string', 'min:3', 'max:1000']], ['comment.required' => 'Give a reason for rejecting.']);
        $r = $this->svc->reject($approval, $request->user(), $data['comment']);

        return redirect()->route('approvals.show', $r)->with('success', "{$r->request_number} rejected. Nothing was changed.");
    }

    public function cancel(Request $request, ApprovalRequest $approval)
    {
        $r = $this->svc->cancel($approval, $request->user());

        return redirect()->route('approvals.show', $r)->with('success', "{$r->request_number} cancelled.");
    }

    // --------------------------------------------------------------- rules (company admin)

    public function rules()
    {
        $rules = collect(array_keys(ApprovalRule::ACTIONS))->mapWithKeys(fn ($a) => [$a => ApprovalRule::firstOrNew(['action' => $a], ['is_active' => false, 'min_amount' => 0, 'level1_role' => 'company_admin'])]);

        return view('approvals.rules', ['rules' => $rules, 'roles' => ['asset_manager' => Role::AssetManager->label().' (or higher)', 'company_admin' => Role::CompanyAdmin->label()]]);
    }

    public function saveRules(Request $request)
    {
        $data = $request->validate([
            'rules' => ['required', 'array'],
            'rules.*.is_active' => ['nullable', 'boolean'],
            'rules.*.min_amount' => ['required', 'numeric', 'min:0', 'max:9999999999999'],
            'rules.*.level1_role' => ['required', 'in:asset_manager,company_admin'],
            'rules.*.level2_role' => ['nullable', 'in:asset_manager,company_admin'],
            'rules.*.level2_min_amount' => ['nullable', 'numeric', 'min:0', 'max:9999999999999'],
        ]);
        foreach (ApprovalRule::ACTIONS as $action => $_) {
            $in = $data['rules'][$action] ?? null;
            if (! $in) {
                continue;
            }
            ApprovalRule::updateOrCreate(['action' => $action], [
                'is_active' => (bool) ($in['is_active'] ?? false),
                'min_amount' => $in['min_amount'],
                'level1_role' => $in['level1_role'],
                'level2_role' => $in['level2_role'] ?: null,
                'level2_min_amount' => ($in['level2_role'] ?? null) && ($in['level2_min_amount'] ?? '') !== '' ? $in['level2_min_amount'] : null,
            ]);
        }

        return redirect()->route('approvals.rules')->with('success', 'Approval rules saved. They apply to new requests; pending requests keep the levels they were raised with.');
    }
}
