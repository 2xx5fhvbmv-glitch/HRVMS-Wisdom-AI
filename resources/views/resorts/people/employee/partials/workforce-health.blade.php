{{-- Wave C: workforce health (WorkforceHealth::summary — numbers computed and dept-scoped; AI only rewords the bullets) --}}
@if(!empty($workforceHealth))
    @php $wm = $workforceHealth['metrics']; @endphp
    <div class="card wai-narrative mb-3" id="workforceHealthCard">
        <div class="wai-head">
            <h2>Workforce Health</h2>
            <div class="wai-head-meta"><span>{{ $workforceHealth['ai'] ? 'Summary by WAI' : 'Computed summary' }}</span></div>
        </div>
        <div class="p-3">
        <div class="row g-2 text-center small mb-2">
            @foreach([
                ['Headcount', $wm['headcount'], ($wm['headcount_change_90d'] >= 0 ? '+' : '') . $wm['headcount_change_90d'] . ' in 90 days'],
                ['Turnover (12 mo)', $wm['turnover_12m_pct'] . '%', $wm['leavers_12m'] . ' leavers'],
                ['Absence (30 days)', $wm['absence_rate_30d_pct'] . '%', $wm['absent_days_30d'] . ' of ' . $wm['rostered_days_30d'] . ' rostered days'],
                ['Overtime (30 days)', $wm['approved_overtime_hours_30d'] . ' h', 'approved'],
                ['Probation ending', $wm['probation_ending_30d'], 'next 30 days'],
                ['Open vacancies', $wm['open_vacancy_positions'], 'positions'],
                ['Expat documents', $wm['expat_docs_expired'] + $wm['expat_docs_expiring_30d'], $wm['expat_docs_expired'] . ' expired, ' . $wm['expat_docs_expiring_30d'] . ' expiring'],
            ] as [$label, $value, $sub])
                <div class="col">
                    <div class="text-muted">{{ $label }}</div>
                    <div class="fw-bold fs-5">{{ $value }}</div>
                    <div class="text-muted">{{ $sub }}</div>
                </div>
            @endforeach
        </div>
        <ul class="mb-0 ps-3">
            @foreach($workforceHealth['bullets'] as $b)<li>{{ $b }}</li>@endforeach
        </ul>
        </div>
    </div>
@endif
