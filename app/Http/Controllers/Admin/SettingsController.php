<?php
namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Validation\ValidationException;
use App\Models\ResortSiteSettings;
use App\Models\Settings;
use App\Models\Admin;
use App\Helpers\Common;
use DB;
use File;
class SettingsController extends Controller
{
  public function updateSettings()
  {

    try {
      $data = Settings::first();
      $dateFormats = Common::getDateFormats();
      $timeFormats = Common::getTimeFormats();

      return view('admin.settings.update')->with(
        compact(
          'data',
          'dateFormats',
          'timeFormats',
        )
      );
    } catch( \Exception $e ) {
      \Log::emergency( "File: ".$e->getFile() );
      \Log::emergency( "Line: ".$e->getLine() );
      \Log::emergency( "Message: ".$e->getMessage() );
    }
  }

  public function saveSettings(Request $request)
  {
    try {
      $settings = Settings::first();
      if (!$settings) {
        return response()->json([
          'success' => false,
          'msg'     => 'Settings row is missing — seed `settings` table before editing.',
        ]);
      }

      // Audit run-5 N17: real images only, named by their content (not the client's extension), and only the
      // form's own text fields are saved — the logo columns can't be set to an arbitrary path by a plain input.
      $images = ['site_logo' => 'logo', 'footer_logo' => 'footer_logo', 'admin_logo' => 'admin_logo', 'header_logo' => 'header_logo', 'site_favicon' => 'favicon'];
      $validator = \Validator::make($request->all(), array_fill_keys(array_keys($images), 'nullable|file|mimes:png,jpg,jpeg,webp,ico|max:5120'));
      if ($validator->fails()) {
        return response()->json(['success' => false, 'msg' => $validator->errors()->first()]);
      }
      foreach (array_keys($images) as $field) {   // the bytes must decode as an image, whatever the name/MIME claims
        if ($request->hasFile($field) && @getimagesize($request->file($field)->getRealPath()) === false) {
          return response()->json(['success' => false, 'msg' => 'The ' . str_replace('_', ' ', $field) . ' must be an image.']);
        }
      }

      $input = $request->only(['site_title', 'email_address', 'contact_number', 'admin_email', 'date_format', 'time_format',
        'currency_symbol', 'address_1', 'address_2', 'website', 'support_email', 'contents']);

      foreach ($images as $field => $baseName) {
        if (!$request->hasFile($field)) {
          continue;
        }
        $folder = $field === 'site_favicon' ? config('settings.site_favicon_folder') : config('settings.site_logo_folder');
        if ($settings->$field != '' && \File::exists($folder . '/' . basename($settings->$field))) {
          unlink($folder . '/' . basename($settings->$field));
        }
        $fileName = $baseName . '.' . $request->file($field)->guessExtension();
        Common::uploadFile($request->file($field), $fileName, $folder);
        $input[$field] = $fileName;
      }

      $settings->update($input);

      $response['success'] = true;
      $response['msg'] = __('messages.updateSuccess', [ 'name' => 'Settings' ]);
      return response()->json($response);
    } catch (\Exception $e) {
      \Log::emergency( "File: ".$e->getFile() );
      \Log::emergency( "Line: ".$e->getLine() );
      \Log::emergency( "Message: ".$e->getMessage() );

      $response['success'] = false;
      $response['msg'] = $e->getMessage();
      return response()->json($response);
    }
  }
}
