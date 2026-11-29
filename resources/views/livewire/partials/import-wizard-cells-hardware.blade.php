@scope('cell_pc_name', $row)
    <span class="font-mono font-medium">{{ $row['pc_name'] ?? '-' }}</span>
@endscope

@scope('cell_n_code', $row)
    {{ $row['data']['n_code'] ?? '-' }}
@endscope

@scope('cell_type', $row)
    {{ $row['data']['type'] ?? '-' }}
@endscope

@scope('cell_cpu', $row)
    <span class="font-mono text-xs">{{ $row['data']['cpu'] ?? '-' }}</span>
@endscope

@scope('cell_ram', $row)
    {{ $row['data']['ram'] ?? '-' }}
@endscope

@scope('cell_hdd', $row)
    {{ $row['data']['hdd'] ?? '-' }}
@endscope

@scope('cell_mac', $row)
    <span class="font-mono text-xs">{{ $row['data']['mac'] ?? '-' }}</span>
@endscope
