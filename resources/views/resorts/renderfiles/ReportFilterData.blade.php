@php
    // Reports rule 7 / QA M4: the screen shows the first 1,000 rows plus the true total.
    $reportTotal = count($data);
    $shownRows = $reportTotal > 1000 ? collect($data)->take(1000) : $data;
@endphp
@if(!empty($notice))
    <div class="alert alert-warning mb-2">{{ $notice }}</div>
@elseif($reportTotal > 1000)
    <div class="alert alert-info mb-2">Showing the first 1,000 of {{ number_format($reportTotal) }} rows. Download the report to get all of them (up to 50,000), or narrow the dates or filters.</div>
@endif
<div class="table-responsive">
    <table class="table table-border table-striped">
        <thead>
            <tr>
                @foreach($columns as $column)
                    <th>{{ $column }}</th>
                @endforeach
            </tr>
        </thead>
        <tbody>
            @forelse($shownRows as $row)
                <tr>
                    @foreach($columns as $column)
                        <td>{{ $row[$column] ?? 'N/A' }}</td>
                    @endforeach
                </tr>
            @empty
                <tr>
                    <td colspan="{{ count($columns) }}" class="text-center">No data available</td>
                </tr>
            @endforelse
        </tbody>
    </table>
</div>
