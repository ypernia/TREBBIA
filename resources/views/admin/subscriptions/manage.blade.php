@php
    $active = $subscription->status === 'active';
    $status = $subscription->status === 'trialing' && ! $subscription->isTrialing() ? 'trial_expired' : $subscription->status;
    $renewing = old('operation') === 'renew';
@endphp

<dialog id="subscription-panel" aria-labelledby="subscription-panel-title" open
    class="fixed inset-y-0 right-0 left-auto m-0 h-dvh max-h-none w-full max-w-none overflow-y-auto bg-white text-[#18211f] shadow-xl backdrop:bg-slate-950/50 sm:max-w-lg">
    <div class="flex items-start justify-between gap-4 border-b border-slate-200 p-5 sm:p-6">
        <div class="min-w-0 wrap-anywhere">
            <h2 id="subscription-panel-title" class="text-xl font-bold">Gestionar suscripci&oacute;n</h2>
            <p class="mt-1 text-sm text-slate-600">{{ $subscription->business?->name ?? 'Sin negocio' }}</p>
        </div>
        <a id="close-subscription-panel" href="{{ $listUrl }}" class="rounded-md px-3 py-2 text-sm font-bold text-[#245f57] hover:bg-slate-100">Cerrar</a>
    </div>

    <div class="space-y-5 p-5 sm:p-6">
        <dl class="grid grid-cols-2 gap-3 rounded-md bg-slate-50 p-4 text-sm">
            <div><dt class="text-slate-600">Estado actual</dt><dd class="font-bold">{{ $filterLabels[$status] ?? $status }}</dd></div>
            <div class="min-w-0 wrap-anywhere"><dt class="text-slate-600">Plan actual</dt><dd class="font-bold">{{ $subscription->plan?->name ?? 'Sin plan' }}</dd></div>
            @if ($subscription->current_period_ends_at)
                <div><dt class="text-slate-600">Fin del periodo</dt><dd class="font-bold">{{ $subscription->current_period_ends_at->format('d/m/Y') }}</dd></div>
            @endif
        </dl>

        @if ($errors->any())
            <ul role="alert" class="list-disc space-y-1 rounded-md bg-rose-50 py-3 pr-4 pl-8 text-sm text-rose-900">
                @foreach ($errors->all() as $error)
                    <li>{{ $error }}</li>
                @endforeach
            </ul>
        @endif

        @foreach (['edit' => 'Editar suscripción', 'renew' => ($active ? 'Renovar' : 'Activar')] as $operation => $label)
            @php($restoring = old('operation') === $operation)
            <details class="border-b border-slate-200 pb-4" @if (($operation === 'renew') === $renewing) open @endif>
                <summary class="cursor-pointer font-bold">{{ $label }}</summary>
                <form method="POST" action="{{ route('admin.subscriptions.update', $subscription) }}" class="mt-4 grid gap-4">
                    @csrf
                    @method('PATCH')
                    <input type="hidden" name="operation" value="{{ $operation }}">
                    <input type="hidden" name="redirect_to" value="{{ $listUrl }}">

                    @if ($operation === 'edit')
                        <label class="text-sm font-semibold">Estado
                            <select name="status" class="trebbia-input mt-1" required>
                                @foreach ($statusLabels as $value => $statusLabel)
                                    @continue($value === 'active' && ! $active)
                                    <option value="{{ $value }}" @selected(($restoring ? old('status') : $subscription->status) === $value)>{{ $statusLabel }}</option>
                                @endforeach
                            </select>
                        </label>
                    @else
                        <input type="hidden" name="status" value="active">
                        <p class="rounded-md bg-amber-50 p-3 text-sm text-amber-900">
                            El nuevo periodo empieza hoy y termina el <strong>{{ $renewalDate->format('d/m/Y') }}</strong>.
                        </p>
                    @endif

                    <label class="text-sm font-semibold">Plan
                        <select name="plan_id" class="trebbia-input mt-1" @required($operation === 'renew' && ! $subscription->plan?->is_active)>
                            <option value="">Conservar plan actual</option>
                            @foreach ($plans as $plan)
                                @continue($operation === 'renew' && $plan->monthly_price_cents <= 0)
                                <option value="{{ $plan->id }}" @selected($restoring && (int) old('plan_id') === $plan->id)>{{ $plan->name }}</option>
                            @endforeach
                        </select>
                    </label>
                    <label class="text-sm font-semibold">Motivo del cambio
                        <textarea class="trebbia-input mt-1 resize-none" name="reason" rows="3" maxlength="180" required>{{ $restoring ? old('reason') : '' }}</textarea>
                    </label>
                    <button class="trebbia-button justify-center">{{ $operation === 'edit' ? 'Guardar cambios' : ($active ? 'Confirmar renovación' : 'Confirmar activación') }}</button>
                </form>
            </details>
        @endforeach
    </div>
</dialog>

<script>
    const subscriptionPanel = document.getElementById('subscription-panel');
    subscriptionPanel.removeAttribute('open');
    subscriptionPanel.showModal();
    subscriptionPanel.addEventListener('close', () => {
        window.location.assign(document.getElementById('close-subscription-panel').href);
    });
</script>
