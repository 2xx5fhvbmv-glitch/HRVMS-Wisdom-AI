@extends('emails.layouts.content')

@section('emailContent')
    <p>Hi {{ $recipientName ?? 'there' }},</p>

    <p>{!! $body ?? 'You have a new Incident-module notification.' !!}</p>

    @if(!empty($details) && is_array($details))
        <table cellpadding="6" cellspacing="0" border="0" style="border-collapse:collapse;">
            @foreach($details as $label => $value)
                <tr>
                    <td valign="top"><strong>{{ $label }}:</strong></td>
                    <td>{{ $value }}</td>
                </tr>
            @endforeach
        </table>
    @endif

    @if(!empty($ctaUrl))
        <p style="margin-top:16px;">
            <a href="{{ $ctaUrl }}" class="btn" style="background:#E0FF02;color:#014653;padding:13px 26px;border-radius:8px;text-decoration:none;font-weight:600;font-size:15px;display:inline-block;">
                {{ $ctaLabel ?? 'View in HRVMS' }}
            </a>
        </p>
    @endif

    @if($incidentFooter ?? true)
    <p style="color:#6c757d;font-size:12px;margin-top:18px;">
        You're receiving this because you're a participant in this incident.
        Open HRVMS to view the full details.
    </p>
    @endif
@endsection
