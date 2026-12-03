@scope('cell_full_path', $row)
    <span class="font-mono text-xs">{{ $row['data']['full_path'] ?? '-' }}</span>
@endscope

@scope('cell_unit_type', $row)
    {{ $row['data']['unit_type'] ?? '-' }}
@endscope

@scope('cell_province', $row)
    {{ $row['data']['province'] ?? '-' }}
@endscope

@scope('cell_county', $row)
    {{ $row['data']['county'] ?? '-' }}
@endscope

@scope('cell_status', $row)
    {{ $row['data']['is_active'] ?? $row['data']['status'] ?? '-' }}
@endscope
