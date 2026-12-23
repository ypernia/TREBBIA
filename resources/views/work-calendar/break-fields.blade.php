<label>Profesional
    <select name="professional_id" class="trebbia-input">
        @if ($manages)<option value="">Todo el negocio</option>@endif
        @foreach ($profiles as $profile)
            <option value="{{ $profile->id }}" @selected((string) ($values['professional_id'] ?? '') === (string) $profile->id)>{{ $profile->name }}</option>
        @endforeach
    </select>
</label>
<label>Motivo interno
    <input class="trebbia-input" name="label" value="{{ $values['label'] ?? '' }}" required maxlength="80" placeholder="Almuerzo o descanso">
</label>
<label>Desde <input class="trebbia-input" name="starts_at" type="time" required value="{{ substr($values['starts_at'] ?? '12:00', 0, 5) }}"></label>
<label>Hasta <input class="trebbia-input" name="ends_at" type="time" required value="{{ substr($values['ends_at'] ?? '13:00', 0, 5) }}"></label>
<fieldset class="md:col-span-2">
    <legend>Días de la semana</legend>
    @if ($editing)
        <select class="trebbia-input" name="weekdays[]" required>
            @foreach ($days as $day => $label)
                <option value="{{ $day }}" @selected(in_array($day, $values['weekdays'] ?? []))>{{ $label }}</option>
            @endforeach
        </select>
    @else
        <div class="flex flex-wrap gap-3">
            @foreach ($days as $day => $label)
                <label><input type="checkbox" name="weekdays[]" value="{{ $day }}" @checked(in_array($day, $values['weekdays'] ?? []))> {{ $label }}</label>
            @endforeach
        </div>
    @endif
</fieldset>
<label class="md:col-span-2"><input type="hidden" name="is_active" value="0"><input type="checkbox" name="is_active" value="1" @checked($values['is_active'] ?? true)> Descanso activo</label>
