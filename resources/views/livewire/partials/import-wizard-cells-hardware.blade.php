@scope('cell_pc_name', $row)
    <span class="font-mono font-medium">{{ $row['pc_name'] ?? '-' }}</span>
@endscope

@scope('cell_n_code', $row)
    {{ $row['n_code'] ?? '-' }}
@endscope

@scope('cell_type', $row)
    {{ $row['type'] ?? '-' }}
@endscope

@scope('cell_cpu', $row)
    <span class="font-mono text-xs">{{ $row['cpu'] ?? '-' }}</span>
@endscope

@scope('cell_ram', $row)
    {{ $row['ram'] ?? '-' }}
@endscope

@scope('cell_hdd', $row)
    {{ $row['hdd'] ?? '-' }}
@endscope

@scope('cell_mac', $row)
    <span class="font-mono text-xs">{{ $row['mac'] ?? '-' }}</span>
@endscope
