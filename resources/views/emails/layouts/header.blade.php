<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="color-scheme" content="light">
  <meta name="supported-color-schemes" content="light">
  <title>Wisdom AI</title>
  <style>
    :root { color-scheme: light; }
    body { margin:0; padding:0; background:#F9F8F1; }
    img { border:0; outline:none; text-decoration:none; }
    /* Body copy. Emails put their own <p>, <strong>, <a> and tables in here. */
    .mb, .mb td { font-family:-apple-system,BlinkMacSystemFont,"Segoe UI","Helvetica Neue",Arial,sans-serif; font-size:15px; line-height:1.6; color:#33474c; }
    .mb p { margin:0 0 14px; font-size:15px; line-height:1.6; font-weight:400; text-align:left; }
    .mb h1, .mb h2, .mb h3, .mb h5 { margin:0 0 14px; color:#014653; font-weight:600; line-height:1.3; text-align:left; }
    .mb h1 { font-size:22px; } .mb h2 { font-size:19px; } .mb h3, .mb h5 { font-size:16px; }
    .mb strong { color:#014653; font-weight:600; }
    .mb a { color:#014653; }
    .mb hr { border:0; border-top:1px solid #ECE9DB; margin:20px 0; }
    .mb ul, .mb ol { margin:0 0 14px; padding-left:20px; text-align:left; }
    /* Every button, whatever colour the message set inline (red, teal, blue...) becomes the one lime button. */
    .mb a.btn, .mb a.button, .mb a[style*="background"] { display:inline-block !important; background:#E0FF02 !important; color:#014653 !important; padding:13px 26px !important; border:0 !important; border-radius:8px !important; font-size:15px !important; font-weight:600 !important; line-height:1.3 !important; text-decoration:none !important; margin:4px 0 6px !important; }
    @media only screen and (max-width:600px) {
      .shell { padding:16px 8px !important; }
      .pad { padding-left:24px !important; padding-right:24px !important; }
    }
  </style>
</head>
<body style="margin:0;padding:0;background:#F9F8F1;">
  <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" bgcolor="#F9F8F1" style="background:#F9F8F1;">
    <tr><td align="center" class="shell" style="padding:32px 16px;">
      <table role="presentation" width="560" cellpadding="0" cellspacing="0" border="0" bgcolor="#ffffff" style="width:100%;max-width:560px;background:#ffffff;border:1px solid #ECE9DB;border-radius:14px;">
        <tr><td class="pad" style="padding:32px 40px 0;">
          @php
            // Resort-scoped logo, not Wisdom's — resolved from whichever
            // caller passed $resortLogo explicitly (queued mailables, which
            // render in a worker process with no Auth session), else from
            // the currently-authenticated resort-admin/mobile session (the
            // common case: these emails render inline during the request).
            // No resort context at all (super-admin-panel registration,
            // password reset — both fire before/outside a resort session)
            // falls through to Wisdom's own logo, which is correct for
            // those two flows.
            $__resortLogo = $resortLogo ?? null;
            if (empty($__resortLogo)) {
                $__resortUser = auth('resort-admin')->user() ?? auth('api')->user() ?? null;
                if ($__resortUser && !empty($__resortUser->resort_id)) {
                    $__resortLogo = \App\Helpers\Common::GetResortLogo($__resortUser->resort_id);
                }
            }
          @endphp
          <img src="{{ $__resortLogo ?: URL::asset('assets/images/header_logo.png') }}" alt="" width="132" style="display:block;width:132px;max-width:100%;height:auto;border-radius:6px;">
        </td></tr>
        <tr><td class="pad mb" style="padding:28px 40px 36px;">
