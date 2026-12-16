@if ($context)
    <p class="mb-2">{{ implode(' · ', $context) }}</p>
@endif
<dl class="mb-4 grid gap-2 sm:grid-cols-2">
    @foreach ($summary as $key => $value)
        <div>
            <dt class="font-medium">{{ $fields[$key]['label'] }}</dt>
            <dd class="whitespace-pre-wrap break-words">{{ $value === null || $value === '' ? '—' : (is_bool($value) ? ($value ? 'Да' : 'Нет') : (in_array($key, ['issue_date', 'due_date'], true) ? \Carbon\CarbonImmutable::parse($value)->format('d.m.Y') : $value)) }}</dd>
        </div>
    @endforeach
</dl>
