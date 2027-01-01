@extends('resorts.layouts.app')
@section('page_tab_title' ,$page_title)

@section('content')
    <div class="body-wrapper pb-5">
        <div class="container-fluid">
            <div class="page-hedding">
                <div class="row  g-3">
                    <div class="col-auto">
                        <div class="page-title">
                            <span>Support</span>
                            <h1>{{ $page_title }}</h1>
                        </div>
                    </div>                       
                </div>
            </div>

            <div class="card card-billingInvoiceSupport">
                <div class="row g-3 g-2 align-items-center justify-content-between">
                    <div class="col-auto">
                        <div class="d-flex align-items-center">
                            <div>
                                <h6> #{{$support->ticketID}}</h6>
                                <p>Category: {{ $support->support_category->name ?? 'N/A' }}</p>
                                <p>Subject: {{$support->subject}}</p>
                            </div>
                        </div>
                    </div>
                    <div class="col-auto">
                        <span id="chatStatus" class="chatStatus-text online">{{$support->status}}</span>
                    </div>
                </div>
                
                <div class="billingInvoiceChart-block">
                    <div>
                        <div>
                            {{-- Older tickets kept their files only on the ticket, not on a first message. --}}
                            @if($support->attachments && !$supportEmails->contains('attachments', $support->attachments))
                                <div class="attachments mb-3">Attachments: @include('partials._support_files', ['files' => $support->attachments, 'ticketId' => $support->id, 'route' => 'resort.supports.file'])</div>
                            @endif
                            @foreach($supportEmails as $message)
                                @php
                                    $isCurrentUser = ($message->sender_id == $loggedInEmployee); // Assuming auth user ID is available
                                    $positionClass = $isCurrentUser ? 'right' : ''; // Add 'right' class for sender messages
                                    $userImage = $isCurrentUser ? asset('assets/images/user-3.svg') : asset('assets/images/user-2.svg');
                                @endphp

                                <div class="chat-msg {{ $positionClass }}">
                                    <!-- <div class="img-circle">
                                        <img src="{{ $userImage }}" alt="user">
                                    </div> -->
                                    <div class="msg">
                                        <div class="time">{{ \Carbon\Carbon::flexible($message->created_at)->format('d-M-Y h:i A') }}</div>
                                        <div class="content">
                                            {{-- Support M1 / rule 7: the support team's reply keeps safe formatting; an employee's text is escaped once. --}}
                                            <div>{!! $message->sender === 'admin' ? \App\Models\Support::sanitizeReplyHtml(html_entity_decode($message->message, ENT_QUOTES | ENT_HTML5)) : nl2br(e(html_entity_decode($message->message, ENT_QUOTES | ENT_HTML5))) !!}</div>
                                            
                                            @if(!empty($message->attachments))
                                                <div class="attachments">@include('partials._support_files', ['files' => $message->attachments, 'ticketId' => $support->id, 'route' => 'resort.supports.file'])</div>
                                            @endif
                                        </div>
                                    </div>
                                </div>
                            @endforeach
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
@include('resorts._emotional_buttons_v2_styles')
@endsection

@section('import-css')
@endsection
