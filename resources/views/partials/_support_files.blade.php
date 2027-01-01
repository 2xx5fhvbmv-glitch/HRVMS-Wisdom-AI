{{-- Files of a support ticket or message, any stored shape. $files = the JSON column, $ticketId, $route = resort.supports.file | admin.supports.file --}}
@foreach(\App\Services\Support\TicketFiles::forView($files) as $file)
    <a href="{{ route($route, [$ticketId, $file['key']]) }}" target="_blank" rel="noopener" class="attachment-link d-inline-block me-2"><i class="fas fa-paperclip"></i> {{ $file['name'] }}</a>
@endforeach
