@extends('admin.layouts.app')
@section('page_tab_title', 'AI Usage')

@section('content')
<div class="content-wrapper">
  <section class="content">
    <div class="container-fluid">
      <div class="card">
        <div class="card-header">
          <h1>AI Usage</h1>
          <p class="text-muted mb-0">AI calls per organization and feature. A cache hit is a file already read once — answered without a new AI call.</p>
        </div>
        <div class="card-body">
          <form method="get" class="form-inline mb-3">
            <label class="mr-2" for="month">Month</label>
            <input type="month" id="month" name="month" value="{{ $month }}" class="form-control mr-2">
            <button type="submit" class="btn btn-primary">Show</button>
          </form>

          @php($all = $rows->flatten())
          <p class="mb-3">
            <strong>{{ number_format($all->sum('calls')) }}</strong> calls ·
            <strong>{{ number_format($all->sum('cache_hits')) }}</strong> cache hits ·
            <strong>{{ number_format($all->sum('prompt_tokens') + $all->sum('completion_tokens')) }}</strong> tokens ·
            <strong>${{ number_format($all->sum('cost_usd'), 4) }}</strong>
          </p>

          @if($rows->isEmpty())
            <p class="text-muted mb-0">No AI usage recorded for this month.</p>
          @else
            <div class="table-responsive">
              <table class="table table-bordered table-sm">
                <thead>
                  <tr>
                    <th>Organization / Feature</th>
                    <th class="text-right">Calls</th>
                    <th class="text-right">Errors</th>
                    <th class="text-right">Cache hits</th>
                    <th class="text-right">Prompt tokens</th>
                    <th class="text-right">Of which cached</th>
                    <th class="text-right">Completion tokens</th>
                    <th class="text-right">Cost (USD)</th>
                  </tr>
                </thead>
                <tbody>
                  @foreach($rows as $resortId => $features)
                    <tr class="table-active font-weight-bold">
                      <td>{{ $resortId ? ($names[$resortId] ?? 'Organization #' . $resortId) : 'No organization' }}</td>
                      <td class="text-right">{{ number_format($features->sum('calls')) }}</td>
                      <td class="text-right">{{ number_format($features->sum('errors')) }}</td>
                      <td class="text-right">{{ number_format($features->sum('cache_hits')) }}</td>
                      <td class="text-right">{{ number_format($features->sum('prompt_tokens')) }}</td>
                      <td class="text-right">{{ number_format($features->sum('cached_tokens')) }}</td>
                      <td class="text-right">{{ number_format($features->sum('completion_tokens')) }}</td>
                      <td class="text-right">${{ number_format($features->sum('cost_usd'), 4) }}</td>
                    </tr>
                    @foreach($features as $f)
                      <tr>
                        <td class="pl-4"><code>{{ $f->feature }}</code></td>
                        <td class="text-right">{{ number_format($f->calls) }}</td>
                        <td class="text-right">{{ number_format($f->errors) }}</td>
                        <td class="text-right">{{ number_format($f->cache_hits) }}</td>
                        <td class="text-right">{{ number_format($f->prompt_tokens) }}</td>
                        <td class="text-right">{{ number_format($f->cached_tokens) }}</td>
                        <td class="text-right">{{ number_format($f->completion_tokens) }}</td>
                        <td class="text-right">{{ $f->cost_usd === null ? '—' : '$' . number_format($f->cost_usd, 4) }}</td>
                      </tr>
                    @endforeach
                  @endforeach
                </tbody>
              </table>
            </div>
          @endif
        </div>
      </div>
    </div>
  </section>
</div>
@endsection
