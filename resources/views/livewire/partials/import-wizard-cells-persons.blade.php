@scope('cell_n_code', $row)
    <span class="font-mono font-medium">{{ $row['data']['n_code'] ?? '-' }}</span>
@endscope

@scope('cell_f_name', $row)
    {{ $row['data']['f_name'] ?? '-' }}
@endscope

@scope('cell_l_name', $row)
    {{ $row['data']['l_name'] ?? '-' }}
@endscope

@scope('cell_t_id', $row)
    {{ $row['data']['t_id'] ?? '-' }}
@endscope

@scope('cell_e_id', $row)
    {{ $row['data']['e_id'] ?? '-' }}
@endscope

@scope('cell_s_id', $row)
    {{ $row['data']['s_id'] ?? '-' }}
@endscope

@scope('cell_r_id', $row)
    {{ $row['data']['r_id'] ?? '-' }}
@endscope

@scope('cell_u_id', $row)
    {{ $row['data']['u_id'] ?? '-' }}
@endscope
