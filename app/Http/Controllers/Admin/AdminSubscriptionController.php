<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\PlatformAuditLog;
use App\Models\Plan;
use App\Models\Subscription;
use App\Services\PlanCatalog;
use App\Services\SubscriptionManager;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class AdminSubscriptionController extends Controller
{
    public function index(Request $request, PlanCatalog $planCatalog): View
    {
        $plans = $planCatalog->sync();
        $now = now();
        $until = $now->copy()->addDays(7);
        $statusLabels = $this->statusLabels();
        $filterLabels = $statusLabels + ['trial_expired' => 'Prueba vencida', 'due_soon' => 'Por vencer'];
        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:120'],
            'status' => ['nullable', Rule::in(array_keys($filterLabels))],
            'plan' => ['nullable', 'integer'],
            'sort' => ['nullable', Rule::in(['recent', 'due'])],
            'manage' => ['nullable', 'integer'],
        ]);
        $search = trim($filters['q'] ?? '');
        $query = Subscription::query()
            ->when($search !== '', fn (Builder $query) => $query->whereHas('business', fn (Builder $business) => $business
                ->where(fn (Builder $match) => $match
                    ->whereLike('name', '%'.$search.'%')
                    ->orWhereHas('owner', fn (Builder $owner) => $owner->whereLike('email', '%'.$search.'%')))))
            ->when($filters['plan'] ?? null, fn (Builder $query, $plan) => $query->where('plan_id', $plan));

        $summary = [];
        foreach (['active' => 'Activas', 'trialing' => 'En prueba', 'due_soon' => 'Por vencer', 'past_due' => 'Pago pendiente'] as $status => $label) {
            $summary[$status] = [
                'label' => $label,
                'count' => $this->filterStatus(clone $query, $status, $now, $until)->count(),
            ];
        }

        $this->filterStatus($query, $filters['status'] ?? null, $now, $until);
        if (($filters['sort'] ?? null) === 'due') {
            $date = "case when status = 'trialing' then trial_ends_at when status in ('active', 'past_due') then current_period_ends_at end";
            $query->orderByRaw("case when ($date) >= ? then 0 else 1 end", [$now])
                ->orderByRaw("case when ($date) >= ? then ($date) end", [$now]);
        }

        return view('admin.subscriptions.index', [
            'plans' => $plans,
            'filterPlans' => Plan::query()->whereIn('id', Subscription::query()->select('plan_id'))->orderBy('name')->get(),
            'statusLabels' => $statusLabels,
            'filterLabels' => $filterLabels,
            'summary' => $summary,
            'filters' => $filters,
            'renewalDate' => $now->copy()->addMonthNoOverflow(),
            'managedSubscription' => isset($filters['manage'])
                ? Subscription::with(['business.owner', 'plan'])->findOrFail($filters['manage'])
                : null,
            'subscriptions' => $query->with(['business.owner', 'plan'])->latest('id')->paginate(15)->appends($request->except('manage')),
        ]);
    }

    private function filterStatus(Builder $query, ?string $status, CarbonInterface $now, CarbonInterface $until): Builder
    {
        return match ($status) {
            null, '' => $query,
            'trial_expired' => $query->where('status', Subscription::STATUS_TRIALING)
                ->where(fn (Builder $trial) => $trial->where('trial_ends_at', '<=', $now)->orWhereNull('trial_ends_at')),
            'trialing' => $query->where('status', Subscription::STATUS_TRIALING)->where('trial_ends_at', '>', $now),
            'due_soon' => $query->where(fn (Builder $due) => $due
                ->where(fn (Builder $trial) => $trial->where('status', Subscription::STATUS_TRIALING)->whereBetween('trial_ends_at', [$now, $until]))
                ->orWhere(fn (Builder $active) => $active->where('status', Subscription::STATUS_ACTIVE)->whereBetween('current_period_ends_at', [$now, $until]))),
            default => $query->where('status', $status),
        };
    }

    public function update(Request $request, Subscription $subscription, SubscriptionManager $manager): RedirectResponse
    {
        $attributes = $request->validate([
            'status' => ['required', Rule::in(array_keys($this->statusLabels()))],
            'plan_id' => ['nullable', Rule::exists('plans', 'id')->where('is_active', true)],
            'reason' => ['required', 'string', 'max:180'],
            'redirect_to' => ['nullable', 'url'],
            'operation' => ['nullable', Rule::in(['edit', 'renew'])],
        ]);

        $plan = ($attributes['plan_id'] ?? null)
            ? Plan::where('is_active', true)->findOrFail($attributes['plan_id'])
            : $subscription->plan;

        $operation = $attributes['operation'] ?? null;
        $status = $operation === 'renew' ? Subscription::STATUS_ACTIVE : $attributes['status'];
        $activation = $status === Subscription::STATUS_ACTIVE && ($operation === 'renew' || $subscription->status !== Subscription::STATUS_ACTIVE);
        if ($operation === 'edit' && $activation) {
            return back()->withInput()->withErrors(['status' => 'Usa Activar para iniciar un nuevo periodo.']);
        }
        if ($status === Subscription::STATUS_ACTIVE && (! $plan?->is_active || $plan->monthly_price_cents <= 0)) {
            return back()->withInput()->withErrors(['plan_id' => 'Selecciona un plan de pago vigente.']);
        }

        DB::transaction(function () use ($manager, $subscription, $plan, $status, $activation, $request, $attributes): void {
            if ($activation) {
                $manager->activate($subscription, $plan);
            } else {
                $manager->transition($subscription, $status, $plan, 'platform_admin_update', renewPeriod: false);
            }

            PlatformAuditLog::record(
                $request,
                'subscription.updated',
                $subscription,
                [
                    'status' => $status,
                    'plan_id' => $plan?->id,
                ],
                $subscription->business_id,
                $attributes['reason'],
            );
        });

        if (! empty($attributes['redirect_to']) && str_starts_with($attributes['redirect_to'], url('/admin'))) {
            return redirect()->to($attributes['redirect_to'])->with('status', 'Suscripcion actualizada.');
        }

        return redirect()->route('admin.subscriptions.index')->with('status', 'Suscripcion actualizada.');
    }

    private function statusLabels(): array
    {
        return [
            Subscription::STATUS_TRIALING => 'Prueba',
            Subscription::STATUS_ACTIVE => 'Activa',
            Subscription::STATUS_PAST_DUE => 'Pago pendiente',
            Subscription::STATUS_EXPIRED => 'Expirada',
            Subscription::STATUS_CANCELLED => 'Cancelada',
            Subscription::STATUS_SUSPENDED => 'Suspendida',
        ];
    }
}
