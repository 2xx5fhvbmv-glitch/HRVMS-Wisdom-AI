@include('emails.layouts.header')
@php
    // Any link a message styled as a coloured button (red, teal, blue...) gets the one lime
    // button style written INLINE, so Outlook desktop (which ignores the <style> override in
    // header.blade.php) matches too. Covers PHP-string bodies and DB-stored templates alike.
    $__btn = 'background:#E0FF02;color:#014653;padding:13px 26px;border-radius:8px;text-decoration:none;font-weight:600;font-size:15px;display:inline-block;';
    $__body = preg_replace_callback('/<a\b[^>]*>/i', function ($tag) use ($__btn) {
        return preg_replace_callback('/\bstyle\s*=\s*(?:"[^"]*"|\'[^\']*\')/i', function ($s) use ($__btn) {
            return stripos($s[0], 'background') !== false ? 'style="' . $__btn . '"' : $s[0];
        }, $tag[0]);
    }, $__env->yieldContent('emailContent'));
@endphp
{!! $__body !!}
@include('emails.layouts.footer')
