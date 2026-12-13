        </td></tr>
        @php
          $__footerBrand = $resortName ?? null;
          if (empty($__footerBrand)) {
            $__resortUser = auth('resort-admin')->user() ?? auth('api')->user() ?? null;
            if ($__resortUser && !empty($__resortUser->resort_id)) {
              $__footerBrand = optional($__resortUser->resort)->resort_name;
            }
          }
        @endphp
        <tr><td class="pad" style="padding:16px 40px;background:#FBFAF5;border-top:1px solid #F1EFE4;border-radius:0 0 14px 14px;font-family:-apple-system,BlinkMacSystemFont,'Segoe UI','Helvetica Neue',Arial,sans-serif;font-size:12px;line-height:1.5;color:#7d8f93;">
          &copy; {{ date('Y') }} {{ $__footerBrand ? $__footerBrand . ' · Sent with Wisdom AI' : 'Wisdom AI' }}
        </td></tr>
      </table>
    </td></tr>
  </table>
</body>
</html>
