<label class="block">Modalidad
<select class="trebbia-input" name="mode">
    @foreach ($options as $value => $label)
        <option value="{{ $value }}" @selected($selected === $value)>{{ $label }}</option>
    @endforeach
</select></label>
<label class="block">Anticipo en pesos COP o porcentaje entero, según modalidad
    <input class="trebbia-input" type="number" min="1" name="deposit" value="{{ $deposit === null ? '' : intdiv($deposit, 100) }}">
</label>
