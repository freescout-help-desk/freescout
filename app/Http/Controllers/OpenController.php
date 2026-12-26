<?php

namespace App\Http\Controllers;

use App\Attachment;
use App\Conversation;
use App\Option;
use App\Thread;
use App\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Validator;

class OpenController extends Controller
{
    /**
     * Create a new controller instance.
     *
     * @return void
     */
    public function __construct()
    {
    }

    /**
     * Setup user from invitation.
     *
     * @return \Illuminate\Http\Response
     */
    public function userSetup($hash, $invite_sent_at)
    {
        if (auth()->user()) {
            return redirect()->route('dashboard');
        }

        // https://github.com/freescout-help-desk/freescout/security/advisories/GHSA-jqj5-r72v-v29g
        $hash = trim($hash);

        $user = null;
        if (strlen($hash) == User::INVITE_HASH_LENGTH) {
            $user = User::where('invite_hash', $hash)->first();
        }

        if ($user && $user->locale) {
            \Helper::setLocale($user->locale);
        }

        if ($user && !$this->isInviteExpirationValid($invite_sent_at, $user)) {
            $user = null;
        }

        return view('open/user_setup', ['user' => $user]);
    }

    /**
     * Save user from invitation.
     */
    public function userSetupSave($hash, $invite_sent_at, Request $request)
    {
        if (auth()->user()) {
            return redirect()->route('dashboard');
        }

        // https://github.com/freescout-help-desk/freescout/security/advisories/GHSA-jqj5-r72v-v29g
        $hash = trim($hash);

        $user = null;
        if (strlen($hash) == User::INVITE_HASH_LENGTH) {
            $user = User::where('invite_hash', $hash)->first();
        }

        if (!$user) {
            abort(404);
        }

        if (!$this->isInviteExpirationValid($invite_sent_at, $user)) {
            \Helper::denyAccess();
        }

        $validator = Validator::make($request->all(), [
            'email'       => 'required|string|email|max:100|unique:users,email,'.$user->id,
            'password'    => 'required|string|min:8|confirmed',
            'job_title'   => 'max:100',
            'phone'       => 'max:60',
            'timezone'    => 'required|string|max:255',
            'time_format' => 'required',
            'photo_url'   => 'nullable|image|mimes:jpeg,png,jpg,gif',
        ]);
        $validator->setAttributeNames([
            'photo_url'   => __('Photo'),
        ]);

        // The invitation is bound to the address it was sent to.
        $validator->after(function ($validator) use ($user, $request) {
            if (mb_strtolower(trim((string)$request->email)) !== mb_strtolower((string)$user->email)) {
                $validator->errors()->add('email', __('The invitation has been created for another email.'));
            }
        });

        // Photo
        $validator->after(function ($validator) use ($user, $request) {
            if ($request->hasFile('photo_url')) {
                $path_url = $user->savePhoto($request->file('photo_url'));

                if ($path_url) {
                    $user->photo_url = $path_url;
                } else {
                    $validator->errors()->add('photo_url', __('Error occurred processing the image. Make sure that PHP GD extension is enabled.'));
                }
            }
        });

        if ($validator->fails()) {
            return redirect()->route('user_setup', ['hash' => $hash, 'invite_sent_at' => $invite_sent_at])
                        ->withErrors($validator)
                        ->withInput();
        }

        $request_data = [
            'email' => $user->email,
            'password' => $request->password,
            'job_title' => $request->job_title,
            'phone' => $request->phone,
            'timezone' => $request->timezone,
            'time_format' => $request->time_format,
        ];

        $password = bcrypt($request->password);
        $photo_url = $user->photo_url;

        $user = \DB::transaction(function () use ($user, $hash, $invite_sent_at, $request, $request_data, $password, $photo_url) {
            // Lock and revalidate the invitation immediately before consuming it.
            // This prevents concurrent requests from redeeming the same invitation.
            $user = User::where('id', $user->id)
                ->where('invite_hash', $hash)
                ->lockForUpdate()
                ->first();

            if (!$user) {
                abort(404);
            }

            if (!$this->isInviteExpirationValid($invite_sent_at, $user)) {
                \Helper::denyAccess();
            }

            $user->fill($request_data);
            $user->photo_url = $photo_url;
            $user->password = $password;
            $user->invite_state = User::INVITE_STATE_ACTIVATED;
            $user->invite_hash = '';

            $user = \Eventy::filter('user.setup_save', $user, $request);
            $user->save();

            return $user;
        });

        // Login user
        Auth::guard()->login($user);

        \Session::flash('flash_success_floating', __('Welcome to :company_name!', ['company_name' => htmlspecialchars(Option::getCompanyName())]));

        return redirect()->route('dashboard');
    }

    public function isInviteExpirationValid($invite_sent_at_encrypted, $user)
    {
        $invite_sent_at = \Helper::decrypt($invite_sent_at_encrypted, $user->password);

        if ($invite_sent_at == $invite_sent_at_encrypted) {
            return false;
        }

        if (!$invite_sent_at 
            || !is_numeric($invite_sent_at) 
            || (int)$invite_sent_at < time() - User::INVITE_TTL_DAYS*86400
        ) {
            return false;
        }

        return true;
    }

    /*
     * Set a thread as read by customer
     */
    public function setThreadAsRead($conversation_id, $thread_id, $hash)
    {
        $mark_as_read = true;

        $conversation = Conversation::findOrFail($conversation_id);
        $thread = Thread::findOrFail($thread_id);

        if ((int)$thread->conversation_id !== (int)$conversation_id) {
            $mark_as_read = false;
        } elseif (!\Helper::hashEquals($hash, Thread::getOpenTrackingHash($thread, $conversation, $conversation->mailbox))) {
            $mark_as_read = false;
        }

        // We only track the first opening
        if ($mark_as_read && empty($thread->opened_at)) {
            $thread->opened_at = date('Y-m-d H:i:s');
            $thread->save();
            \Eventy::action('thread.opened', $thread, $conversation);
        }

        // We return always the same result for security purposes.
        // Create a 1x1 ttransparent pixel and return it
        $pixel = sprintf('%c%c%c%c%c%c%c%c%c%c%c%c%c%c%c%c%c%c%c%c%c%c%c%c%c%c%c%c%c%c%c%c%c%c%c%c%c%c%c%c%c%c%c', 71, 73, 70, 56, 57, 97, 1, 0, 1, 0, 128, 255, 0, 192, 192, 192, 0, 0, 0, 33, 249, 4, 1, 0, 0, 0, 0, 44, 0, 0, 0, 0, 1, 0, 1, 0, 0, 2, 2, 68, 1, 0, 59);
        $response = \Response::make($pixel, 200);
        $response->header('Content-type', 'image/gif');
        $response->header('Content-Length', 42);
        $response->header('Cache-Control', 'private, no-cache, no-cache=Set-Cookie, proxy-revalidate');
        $response->header('Expires', 'Wed, 11 Jan 2000 12:59:00 GMT');
        $response->header('Last-Modified', 'Wed, 11 Jan 2006 12:59:00 GMT');
        $response->header('Pragma', 'no-cache');

        return $response;
    }

    /**
     * Download an attachment.
     */
    public function downloadAttachment($dir_1, $dir_2, $dir_3, $file_name, Request $request)
    {
        $id = $request->query('id', '');
        $token = $request->query('token', '');
        $attachment = null;

        // Old attachments can not be requested by id.
        if (!$token && $id) {
            return \Helper::denyAccess();
        }

        // Get attachment by id.
        if ($id) {
            $attachment = Attachment::findOrFail($id);
        }
        
        if (!$attachment) {
            $attachment = Attachment::where('file_dir', $dir_1.DIRECTORY_SEPARATOR.$dir_2.DIRECTORY_SEPARATOR.$dir_3.DIRECTORY_SEPARATOR)
                ->where('file_name', $file_name)
                ->firstOrFail();
        }

        // Check attachment name.
        if (mb_strtolower(trim($attachment->file_name)) != mb_strtolower(trim($file_name))) {
            return \Helper::denyAccess();
        }

        // Links to atachments without token have been disabled.
        // https://github.com/freescout-help-desk/freescout/security/advisories/GHSA-wg74-ww4w-2qpc
        //if ($token != $attachment->getToken() && $attachment->token_type != Attachment::TOKEN_TYPE_LEGACY) {
        if (!\Helper::hashEquals($token, $attachment->getToken())) {
            return \Helper::denyAccess();
        }

        // A file which was not uploaded by a user is served only once it belongs
        // to a thread: otherwise public upload forms can be used to host files.
        // Users' own uploads have to be shown in the editor before they get a thread.
        if (!$attachment->thread_id && !$attachment->user_id) {
            abort(404);
        }

        $view_attachment = false;
        $file_ext = strtolower(pathinfo($attachment->file_name, PATHINFO_EXTENSION));

        // Some file type should be viewed in the browser instead of downloading.
        if (in_array($file_ext, config('app.viewable_attachments'))) {
            $view_attachment = true;
        }
        // If HTML file is renamed into .txt for example it will be shown by the browser as HTML.
        if ($view_attachment && $attachment->mime_type) {
            $allowed_mime_type = false;

            foreach (config('app.viewable_mime_types') as $mime_type) {
                if (preg_match('#^'.$mime_type.'$#', $attachment->mime_type)) {
                    $allowed_mime_type = true;
                    break;
                }
            }
            if ($allowed_mime_type) {
                foreach (config('app.non_viewable_mime_types') as $mime_type) {
                    if (preg_match('#^'.$mime_type.'$#', $attachment->mime_type)) {
                        $allowed_mime_type = false;
                        break;
                    }
                }
            }
            if (!$allowed_mime_type) {
                $view_attachment = false;
            }
        }

        // CSP header for extra security.
        $csp_header_value = "script-src 'none'; frame-src 'none'; object-src 'none'; font-src 'none'; connect-src 'none'; media-src 'self'; form-action 'none'; base-uri 'none';";

        // Safari's built-in PDF viewer needs to run scripts inside the PDF
        // document, and the sandbox directive blocks them, so PDFs are shown
        // blank. The 'nosniff' (see ResponseHeaders middleware) still prevents the
        // browser from reinterpreting an application/pdf response as HTML,
        // so sandbox is not added for PDFs.
        // https://github.com/freescout-help-desk/freescout/issues/5788
        if ($attachment->mime_type != 'application/pdf') {
            $csp_header_value .= ' sandbox';
        }

        // https://github.com/freescout-help-desk/freescout/issues/5281
        //
        // The bare sandbox directive gives the attachment document an opaque
        // ("null") origin. The media element the browser's built-in player creates
        // then requests the file cross-origin and is blocked by CORS, so the player
        // appears but never plays. allow-same-origin keeps the real origin.
        // nosniff replaces the protection sandbox was providing here: the browser
        // is not allowed to reinterpret an audio/* response as HTML.
        // https://github.com/freescout-help-desk/freescout/pull/5597
        if (preg_match('#^audio/.*$#', $attachment->mime_type)) {
             //$csp_header_value .= ' allow-scripts';
            $csp_header_value .= ' allow-same-origin';
        }

        // Send file.
        if (config('app.download_attachments_via') == 'apache') {
            // Send using Apache mod_xsendfile.
            $response = response(null)
               ->header('Content-Type', $attachment->mime_type)
               // Laravel adds 'nosniff' by itself.
               //->header('X-Content-Type-Options', 'nosniff')
               ->header('X-Sendfile', $attachment->getLocalFilePath());

            if (!$view_attachment) {
                $response->header('Content-Disposition', 'attachment; filename="'.$attachment->file_name.'"');
            } else {
                $response->header('Content-Security-Policy', $csp_header_value);
            }
        } elseif (config('app.download_attachments_via') == 'nginx') {
            // Send using Nginx.
            $response = response(null)
               ->header('Content-Type', $attachment->mime_type)
               // Laravel adds 'nosniff' by itself.
               //->header('X-Content-Type-Options', 'nosniff')
               ->header('X-Accel-Redirect', $attachment->getLocalFilePath(false));
               
            if (!$view_attachment) {
                $response->header('Content-Disposition', 'attachment; filename="'.$attachment->file_name.'"');
            } else {
                $response->header('Content-Security-Policy', $csp_header_value);
            }
        } else {
            // Send via PHP.
            // In this case whether the file is viewed or downloaded is controlled
            // via the web server config or /storage/app/public/.htaccess.
            $headers = [
                'Content-Type' => $attachment->mime_type,
                // Laravel adds 'nosniff' by itself.
                //'X-Content-Type-Options' => 'nosniff',
            ];
            if ($view_attachment) {
                $headers['Content-Security-Policy'] = $csp_header_value;
            }
            // Storage::download() returns a StreamedResponse, which does not
            // implement HTTP Range requests: no Accept-Ranges, no 206 responses.
            // Browsers disable seeking without it, so audio and video attachments
            // can not be rewound or fast forwarded. BinaryFileResponse handles
            // Range requests, so use it whenever the file is shown in the browser.
            if ($view_attachment && \Helper::isLocalStorage() && $attachment->fileExists()) {
                $response = response()->file(
                    $attachment->getLocalFilePath(),
                    $headers
                );
            } else {
                $response = $attachment->download($view_attachment, $headers);
            }
        }

        return $response;
    }

    /**
     * Needed for the mobile app.
     */
    // public function mobilePing()
    // {
    //     echo file_get_contents(public_path('installer/css/fontawesome.css'));
    // }
}
