@extends('resorts.layouts.app')
@section('page_tab_title', $page_title)

@section('content')
<div class="body-wrapper pb-5">
    <div class="container-fluid">
        <div class="page-hedding">
            <div class="page-title">
                <span>My Documents</span>
                <h1>{{ $page_title }}</h1>
            </div>
        </div>
        <div class="card">
            <p class="text-muted">Open each document, read it, then sign it. When a document is changed you will be asked to sign the new version.</p>
            @if (empty($items))
                <p class="mb-0">There is nothing to sign right now.</p>
            @else
            <div class="table-responsive">
                <table class="table table-sm align-middle mb-0">
                    <thead><tr><th>Document</th><th>Status</th>@if ($staff)<th>Signed by staff</th>@endif<th></th></tr></thead>
                    <tbody>
                    @foreach ($items as $it)
                        <tr>
                            <td>{{ $it['title'] }}</td>
                            <td class="esign-status">
                                @if ($it['signed_at'])
                                    <span class="badge bg-success">Signed {{ \Carbon\Carbon::parse($it['signed_at'])->format('d M Y') }}</span>
                                @else
                                    <span class="badge bg-warning text-dark">Waiting for your signature</span>
                                @endif
                            </td>
                            @if ($staff)
                                <td>{{ $signedCounts[$it['subject_type'] . '|' . $it['subject_id']] ?? 0 }} / {{ $staff }}</td>
                            @endif
                            <td class="text-end">
                                @unless ($it['signed_at'])
                                <button type="button" class="btn btn-sm btn-themeBlue esign-open"
                                    data-type="{{ $it['subject_type'] }}" data-id="{{ $it['subject_id'] }}" data-title="{{ $it['title'] }}"
                                    @if ($it['preview'] === 'file') data-url="{{ route('resort.acknowledgements.file', $it['subject_id']) }}" @else data-text="{{ $it['preview'] }}" @endif
                                >Review &amp; sign</button>
                                @endunless
                            </td>
                        </tr>
                    @endforeach
                    </tbody>
                </table>
            </div>
            @endif
        </div>
    </div>
</div>
@endsection

@section('import-scripts')
<script>
$(document).on('click', '.esign-open', function () {
    var b = $(this);
    ESign.open({
        title: b.data('title'), subjectType: b.data('type'), subjectId: b.data('id'),
        previewUrl: b.data('url') || null, previewText: b.data('url') ? null : String(b.data('text') || ''),
        onAccepted: function () {
            b.closest('tr').find('.esign-status').html('<span class="badge bg-success">Signed today</span>');
            b.remove();
        }
    });
});
</script>
@endsection
