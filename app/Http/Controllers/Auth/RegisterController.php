<?php

namespace App\Http\Controllers\Auth;

use App\Helpers\UserSystemInfo;
use App\Http\Controllers\Controller;
use App\Models\Page;
use App\Models\User;
use App\Models\UserLogin;
use App\Traits\Notify;
use Illuminate\Foundation\Auth\RegistersUsers;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Illuminate\Http\Request;
use Carbon\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Http\JsonResponse;
use Facades\App\Services\Google\GoogleRecaptchaService;

class RegisterController extends Controller
{
    use RegistersUsers, Notify;

    protected $maxAttempts = 3;
    protected $decayMinutes = 5;
    protected $redirectTo = '/user/dashboard';

    public function __construct()
    {
        $this->theme = template();
        $this->middleware('guest');
    }

    /**
     * Show the registration form.
     */
    public function showRegistrationForm($sponsor = null)
    {
        $basic = basicControl();
        if ($basic->registration == 0) {
            return redirect('/')->with('warning', 'Registration Has Been Disabled.');
        }

        if ($sponsor != null) {
            session()->put('sponsor', $sponsor);
        }

        $seo = Page::where(['slug' => 'registration', 'template_name' => getTheme()])->firstOrFail();
        $data = getData();
        $data['pageSeo'] = [
            'page_title' => $seo->page_title,
            'meta_title' => $seo->meta_title,
            'meta_keywords' => implode(',', $seo->meta_keywords ?? []),
            'meta_description' => $seo->meta_description,
            'og_description' => $seo->og_description,
            'meta_robots' => $seo->meta_robots,
            'meta_image' => getFile($seo->meta_image_driver, $seo->meta_image),
            'breadcrumb_image' => $seo->breadcrumb_status
                ? getFile($seo->breadcrumb_image_driver, $seo->breadcrumb_image)
                : null,
        ];

        return view(template() . 'auth.register', $data, compact('sponsor'));
    }

    /**
     * Validator for registration.
     */
    protected function validator(array $data)
    {
        $basicControl = basicControl();

        if ($basicControl->strong_password == 0) {
            $rules['password'] = ['required', 'min:6', 'confirmed'];
        } else {
            $rules['password'] = [
                'required',
                'confirmed',
                Password::min(6)->mixedCase()->letters()->numbers()->symbols()->uncompromised(),
            ];
        }

        // Google or manual recaptcha
        if ($basicControl->google_recaptcha == 1 && $basicControl->google_recaptcha_user_registration == 1) {
            $rules['g-recaptcha-response'] = ['sometimes', 'required'];
        }

        if ($basicControl->manual_recaptcha == 1 && $basicControl->manual_recaptcha_user_registration == 1) {
            $rules['captcha'] = [
                'required',
                Rule::when(
                    (!empty($data['captcha']) && strcasecmp(session()->get('captcha'), $_POST['captcha']) != 0),
                    ['confirmed']
                ),
            ];
        }

        // Basic fields
        $rules['first_name'] = ['required', 'string', 'max:91'];
        $rules['last_name'] = ['required', 'string', 'max:91'];
        $rules['username'] = ['required', 'alpha_dash', 'min:5', 'unique:users,username'];
        $rules['email'] = ['required', 'string', 'email', 'max:255', 'unique:users,email'];

        // ✅ Phone fields removed
        // $rules['phone'] = ['required', 'string', 'unique:users,phone', new PhoneLength($phoneCode)];
        // $rules['phone_code'] = ['required', 'string', 'max:15'];

        $rules['country'] = ['nullable', 'string', 'max:80'];
        $rules['country_code'] = ['nullable', 'string', 'max:80'];

        return Validator::make($data, $rules, [
            'first_name.required' => 'First Name Field is required',
            'last_name.required' => 'Last Name Field is required',
            'g-recaptcha-response.required' => 'The reCAPTCHA field is required.',
        ]);
    }

    /**
     * Create a new user after validation.
     */
    protected function create(array $data)
    {
        $basic = basicControl();
        $sponsor = session()->get('sponsor');
        $sponsorId = $sponsor ? User::where('username', $sponsor)->first() : null;

        return User::create([
            'firstname' => $data['first_name'],
            'lastname' => $data['last_name'],
            'username' => $data['username'],
            'email' => $data['email'],
            'referral_id' => $sponsorId ? $sponsorId->id : null,
            'password' => Hash::make($data['password']),
            // ✅ Removed phone and phone_code
            // 'phone_code' => $data['phone_code'],
            // 'phone' => $data['phone'],
            'country_code' => strtoupper($data['country_code'] ?? ''),
            'country' => $data['country'] ?? '',
            'email_verification' => ($basic->email_verification) ? 0 : 1,
            'sms_verification' => ($basic->sms_verification) ? 0 : 1,
        ]);
    }

    /**
     * Handle the registration request.
     */
    public function register(Request $request)
    {
        $this->validator($request->all())->validate();

        $user = $this->create($request->all());
        $this->guard()->login($user);

        try {
            $this->registered($request, $user);
        } catch (\Throwable $exception) {
            Log::warning('Registration activity metadata could not be saved.', [
                'exception' => $exception::class,
            ]);
        }

        try {
            $msg = ['fullname' => $user->fullname];
            $adminAction = [
                'link' => route('admin.user.edit', $user->id),
                'icon' => 'fas fa-user text-white',
                'image' => getFile($user->image_driver, $user->image),
                'name' => $user->fullname,
            ];
            $userAction = [
                'link' => route('user.profile'),
                'icon' => 'fas fa-user text-white',
            ];
            $userMsg = [
                'name' => $user->fullname,
                'email' => $user->email,
                'date' => dateTime(Carbon::now()),
            ];

            $this->adminPushNotification('REGISTER_NEW_USER_NOTIFY_TO_ADMIN', $msg, $adminAction);
            $this->adminFirebasePushNotification('REGISTER_NEW_USER_NOTIFY_TO_ADMIN', $msg, route('admin.user.edit', $user->id));
            $this->adminMail('REGISTER_NEW_USER_NOTIFY_TO_ADMIN', $msg);
            $this->userPushNotification($user, 'REGISTER_CONFIRMATION', $userMsg, $userAction);
            $this->userFirebasePushNotification($user, 'REGISTER_CONFIRMATION', $userMsg, route('user.profile'));
            $this->sendMailSms($user, 'REGISTER_CONFIRMATION', $userMsg);
        } catch (\Throwable $exception) {
            Log::warning('Registration notifications could not be sent.', [
                'exception' => $exception::class,
            ]);
        }

        if ($request->ajax()) {
            return route('user.home');
        }

        return $request->wantsJson()
            ? new JsonResponse([], 201)
            : redirect($this->redirectPath());
    }

    protected function registered(Request $request, $user)
    {
        try {
            $user->last_login = Carbon::now();
            $user->last_seen = Carbon::now();
            $user->two_fa_verify = ($user->two_fa == 1) ? 0 : 1;
            $user->save();

            $info = @json_decode(json_encode(getIpInfo()), true);
            $ul = [
                'user_id' => $user->id,
                'longitude' => !empty($info['long']) ? implode(',', $info['long']) : null,
                'latitude' => !empty($info['lat']) ? implode(',', $info['lat']) : null,
                'country_code' => !empty($info['code']) ? implode(',', $info['code']) : null,
                'location' => !empty($info['city'])
                    ? implode(',', $info['city']) . ' - ' . @implode(',', @$info['area']) . ' - ' . @implode(',', $info['country']) . ' - ' . @implode(',', $info['code'])
                    : null,
                'country' => !empty($info['country']) ? @implode(',', @$info['country']) : null,
                'ip_address' => UserSystemInfo::get_ip(),
                'browser' => UserSystemInfo::get_browsers(),
                'os' => UserSystemInfo::get_os(),
                'get_device' => UserSystemInfo::get_device(),
            ];

            UserLogin::create($ul);
        } catch (\Throwable $exception) {
            Log::warning('Registration activity metadata could not be recorded.', [
                'exception' => $exception::class,
            ]);
        }
    }

    protected function guard()
    {
        return Auth::guard();
    }
}
