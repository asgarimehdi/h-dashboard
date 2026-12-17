<?php
use Illuminate\Auth\Events\Lockout;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Rule;
use Livewire\Attributes\Title;
use Livewire\Component;

return new class extends Component
{
    protected $layout = 'components.layouts.auth';

    // #2326: per-source-IP failure budget across all accounts, matching the
    // API's IP-only dimension. 25/min instead of the API's 5/min because many
    // staff share a hospital NAT gateway; only failed logins spend this budget,
    // and 25 still cuts the audited ~120/min/IP password-spraying rate sharply.
    protected const IP_ONLY_MAX_ATTEMPTS = 25;

    public string $title = 'Login';

    #[Rule('required|max:10')]
    public string $n_code = '';

    // #1912: max:255 is a size cap only — a 300-char password is valid today
    // (no config/hashing.php, Hash::make has no length limit).
    #[Rule(['required', 'max:255'])]
    public string $password = '';

    public bool $remember = false;

    public function mount()
    {
        // It is logged in
        if (auth()->user()) {
            return redirect('/');
        }
    }

    public function login()
    {
        try {
            $this->validate();

            $this->ensureIsNotRateLimited();

            // #2343: mirror API login — always pay one password-hash check so
            // latency cannot reveal whether n_code belongs to an active user.
            // Soft-deleted accounts are excluded by the default scope and take
            // the same dummy-hash path as an unknown n_code.
            $user = \App\Models\User::where('n_code', $this->n_code)->first();

            static $dummyHash = null;
            if ($dummyHash === null) {
                $dummyHash = \Illuminate\Support\Facades\Hash::make(Str::random(32));
            }

            $userHash = $user !== null ? $user->password : $dummyHash;
            $passwordMatches = \Illuminate\Support\Facades\Hash::check($this->password, $userHash);

            if (! $user || ! $passwordMatches) {
                RateLimiter::hit($this->throttleKey());
                RateLimiter::hit($this->accountThrottleKey());
                RateLimiter::hit($this->ipOnlyThrottleKey());

                throw ValidationException::withMessages([
                    'n_code' => __('نام کاربری یا رمز عبور اشتباه است'),
                ]);
            }

            // #2343: transparently upgrade outdated/weaker password hashes on
            // successful authentication. Persist before Auth::login() so the
            // session stores the upgraded hash (AuthenticateSession compares it).
            if (\Illuminate\Support\Facades\Hash::needsRehash($user->password)) {
                $user->password = \Illuminate\Support\Facades\Hash::make($this->password);
                $user->save();
            }

            Auth::login($user, $this->remember);

            // Only the account-scoped budgets are cleared here; the per-IP
            // failure budget (#2326) must survive a successful login.
            RateLimiter::clear($this->throttleKey());
            RateLimiter::clear($this->accountThrottleKey());

            // لاگین موفق - سشن ری‌جنریت میشه خودکار توسط Laravel
            Session::regenerate();

            // ثبت فعالیت ورود
            \App\Services\ActivityLogService::login();

            // در Livewire 3 از redirect() برای ناوبری کامل استفاده می‌کنیم
            // navigate: true باعث میشه Livewire به جای full reload، wire:navigate استفاده کنه
            return $this->redirect('/', navigate: true);
        } finally {
            // #1912: رمز هرگز نباید در snapshot برگردد. try/finally همهٔ مسیرهای
            // خروج (validate، throttle، رمز اشتباه، موفقیت) را پوشش می‌دهد.
            $this->reset('password');
        }
    }

    /**
     * Ensure the authentication request is not rate limited.
     */
    protected function ensureIsNotRateLimited(): void
    {
        $ipLocked = RateLimiter::tooManyAttempts($this->throttleKey(), 5);
        $accountLocked = RateLimiter::tooManyAttempts($this->accountThrottleKey(), 5);
        $ipOnlyLocked = RateLimiter::tooManyAttempts($this->ipOnlyThrottleKey(), self::IP_ONLY_MAX_ATTEMPTS);

        if (! $ipLocked && ! $accountLocked && ! $ipOnlyLocked) {
            return;
        }

        event(new Lockout(request()));

        $seconds = max(
            RateLimiter::availableIn($this->throttleKey()),
            RateLimiter::availableIn($this->accountThrottleKey()),
            RateLimiter::availableIn($this->ipOnlyThrottleKey()),
        );

        throw ValidationException::withMessages([
            'n_code' => __('auth.throttle', [
                'seconds' => $seconds,
                'minutes' => ceil($seconds / 60),
            ]),
        ]);
    }

    /**
     * Get the authentication rate limiting throttle key.
     *
     * Per account+IP budget (historical dimension), hashed so raw n_code
     * never reaches the cache: RateLimiter::hit() does not hash keys.
     */
    protected function throttleKey(): string
    {
        return 'login-ip:'.hash('sha256', Str::transliterate(Str::lower($this->n_code).'|'.request()->ip()));
    }

    /**
     * #1674: per-account budget, independent of the source IP so rotating
     * IPs cannot reset it.
     */
    protected function accountThrottleKey(): string
    {
        return 'login-account:'.hash('sha256', Str::transliterate(Str::lower($this->n_code)));
    }

    /**
     * #2326: per-source-IP failed-login budget across all accounts, hashed so
     * raw IPs never reach the cache. A successful login never clears it.
     */
    protected function ipOnlyThrottleKey(): string
    {
        return 'login-ip-only:'.hash('sha256', Str::transliterate((string) request()->ip()));
    }
};
?>

{{--  stitch-inspired: woven art + animations, keeps maryUI theme + theme selector  --}}
<div class="min-h-screen flex auth-layout stitch-bg">
    {{-- Issue #1352: blob geometry/gradients live in this nonce'd block
         instead of `style=` attributes. --}}
    <style nonce="{{ Vite::cspNonce() }}">
        .login-blob-a { top: -10%; right: -8%; width: 45%; height: 45%; background: linear-gradient(135deg, #F8B803, #FF750F); }
        .login-blob-b { bottom: -15%; left: -8%; width: 40%; height: 40%; background: linear-gradient(135deg, #F0304E, #7C3AED); animation-delay: -6s; }
        .login-blob-c { top: 35%; left: 35%; width: 35%; height: 35%; background: linear-gradient(135deg, #22D3EE, #F8B803); animation-delay: -12s; }
    </style>
    {{-- Background blobs --}}
    <div class="fixed inset-0 -z-10 overflow-hidden pointer-events-none">
        <div class="stitch-blob stitch-drift login-blob-a"></div>
        <div class="stitch-blob stitch-drift login-blob-b"></div>
        <div class="stitch-blob stitch-drift login-blob-c"></div>
    </div>

    {{-- Brand / Art side --}}
    <div class="hidden lg:flex w-1/2 flex-col justify-between p-12 relative overflow-hidden">
        <div class="relative z-10 stitch-rise">
            <x-app-brand class="text-3xl font-bold" />
        </div>

        <div class="relative z-10 flex-1 flex items-center justify-center my-4">
            <div class="stitch-float w-full max-w-md">
                <x-stitch-health class="w-full h-auto" />
            </div>
        </div>

        <div class="relative z-10 space-y-6 stitch-rise stitch-delay-2">
            <h1 class="text-4xl font-extrabold leading-tight stitch-gradient-text">داشبورد مدیریت سلامت</h1>
            <p class="text-base-content/70 text-lg leading-relaxed">سیستم یکپارچه مدیریت منابع انسانی، نقشه‌های GIS، پایش IT و مدیریت درخواست‌ها</p>
            <div class="flex gap-6 pt-4 text-sm text-base-content/70">
                <span class="flex items-center gap-2">
                    <span class="w-5 h-5 rounded-full bg-primary/20 text-primary flex items-center justify-center"><svg class="w-3 h-3" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="3" d="M5 13l4 4L19 7"/></svg></span>
                    امنیت بالا
                </span>
                <span class="flex items-center gap-2">
                    <span class="w-5 h-5 rounded-full bg-secondary/20 text-secondary flex items-center justify-center"><svg class="w-3 h-3" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="3" d="M5 13l4 4L19 7"/></svg></span>
                    رابط کاربری مدرن
                </span>
            </div>
        </div>
    </div>

    {{-- Login form side --}}
    <div class="flex-1 flex items-center justify-center p-6 sm:p-12">
        <div class="w-full max-w-md">
            {{-- Mobile brand --}}
            <div class="lg:hidden text-center mb-8 stitch-rise">
                <x-app-brand class="text-2xl font-bold mx-auto mb-2" />
                <p class="text-base-content/60 text-sm">داشبورد مدیریت سلامت</p>
            </div>

            {{-- Glass card --}}
            <div class="stitch-card p-8 sm:p-10 space-y-8 stitch-rise stitch-delay-1">

                {{-- Header --}}
                <div class="text-center space-y-2">
                    <div class="w-16 h-16 mx-auto rounded-2xl bg-gradient-to-br from-primary to-secondary flex items-center justify-center mb-4 shadow-lg shadow-primary/30">
                        <svg class="w-8 h-8 text-primary-content" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M16 7a4 4 0 11-8 0 4 4 0 018 0zM12 14a7 7 0 00-7 7h14a7 7 0 00-7-7z"/>
                        </svg>
                    </div>
                    <h2 class="text-2xl font-bold">ورود به حساب کاربری</h2>
                    <p class="text-base-content/50 text-sm">اطلاعات حساب خود را وارد کنید</p>
                </div>

                {{-- Errors --}}
                {{-- #957: role="alert" تا «رمز اشتباه است» واقعاً اعلام شود، نه فقط دیده. --}}
                <x-errors role="alert" title="خطا" description="لطفا موارد خطا را اصلاح نمائید" icon="o-face-frown" class="border-error/30 bg-error/5" />

                {{-- Form --}}
                <form wire:submit="login" class="space-y-5">
                    {{-- Username field --}}
                    <div class="relative group">
                        <div class="absolute inset-y-0 right-0 flex items-center pr-4 pointer-events-none text-base-content/40 group-focus-within:text-primary transition-colors">
                            <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M16 7a4 4 0 11-8 0 4 4 0 018 0zM12 14a7 7 0 00-7 7h14a7 7 0 00-7-7z"/>
                            </svg>
                        </div>
                        <input
                            wire:model="n_code"
                            type="text"
                            id="n_code"
                            required
                            autocomplete="username"
                            placeholder=" "
                            class="peer input input-lg w-full pr-12 bg-base-200/50 border-base-content/10 focus:border-primary focus:bg-base-200 rounded-xl transition-all duration-300 hover:bg-base-200/70"
                        />
                        <label for="n_code" class="absolute right-12 top-1/2 -translate-y-1/2 text-base-content/40 pointer-events-none transition-all duration-300
                            peer-focus:-top-2.5 peer-focus:text-xs peer-focus:text-primary peer-focus:px-1 peer-focus:bg-base-100 peer-focus:right-10
                            peer-[:not(:placeholder-shown)]:-top-2.5 peer-[:not(:placeholder-shown)]:text-xs peer-[:not(:placeholder-shown)]:px-1 peer-[:not(:placeholder-shown)]:bg-base-100 peer-[:not(:placeholder-shown)]:right-10
                           ">
                            کد ملی
                        </label>
                    </div>

                    {{-- Password field --}}
                    <div class="relative group" x-data="{ show: false }">
                        <div class="absolute inset-y-0 right-0 flex items-center pr-4 pointer-events-none text-base-content/40 group-focus-within:text-primary transition-colors">
                            <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 7a2 2 0 012 2m4 0a6 6 0 01-7.743 5.743L11 17H9v2H7v2H4a1 1 0 01-1-1v-2.586a1 1 0 01.293-.707l5.964-5.964A6 6 0 1121 9z"/>
                            </svg>
                        </div>
                        <input
                            wire:model="password"
                            :type="show ? 'text' : 'password'"
                            id="password"
                            required
                            autocomplete="current-password"
                            placeholder=" "
                            class="peer input input-lg w-full pr-12 bg-base-200/50 border-base-content/10 focus:border-primary focus:bg-base-200 rounded-xl transition-all duration-300 hover:bg-base-200/70"
                        />
                        <label for="password" class="absolute right-12 top-1/2 -translate-y-1/2 text-base-content/40 pointer-events-none transition-all duration-300
                            peer-focus:-top-2.5 peer-focus:text-xs peer-focus:text-primary peer-focus:px-1 peer-focus:bg-base-100 peer-focus:right-10
                            peer-[:not(:placeholder-shown)]:-top-2.5 peer-[:not(:placeholder-shown)]:text-xs peer-[:not(:placeholder-shown)]:px-1 peer-[:not(:placeholder-shown)]:bg-base-100 peer-[:not(:placeholder-shown)]:right-10
                           ">
                            رمز عبور
                        </label>
                        {{-- Toggle password visibility --}}
                        <button type="button" @click="show = !show" class="absolute inset-y-0 left-0 flex items-center pl-4 text-base-content/40 hover:text-primary transition-colors">
                            <svg x-show="!show" class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z"/>
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M2.458 12C3.732 7.943 7.523 5 12 5c4.478 0 8.268 2.943 9.542 7-1.274 4.057-5.064 7-9.542 7-4.477 0-8.268-2.943-9.542-7z"/>
                            </svg>
                            <svg x-show="show" x-cloak class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13.875 18.825A10.05 10.05 0 0112 19c-4.478 0-8.268-2.943-9.543-7a9.97 9.97 0 011.563-3.029m5.858.908a3 3 0 114.243 4.243M9.878 9.878l4.242 4.242M9.88 9.88l-3.29-3.29m7.532 7.532l3.29 3.29M3 3l3.59 3.59m0 0A9.953 9.953 0 0112 5c4.478 0 8.268 2.943 9.543 7a10.025 10.025 0 01-4.132 5.411m0 0L21 21"/>
                            </svg>
                        </button>
                    </div>

                    {{-- Remember & forgot --}}
                    <div class="flex items-center justify-between text-sm">
                        <label class="flex items-center gap-2 cursor-pointer">
                            <input wire:model="remember" type="checkbox" class="checkbox checkbox-primary checkbox-sm" />
                            <span class="text-base-content/60">مرا به خاطر بسپار</span>
                        </label>
                        <a href="#" class="text-primary hover:underline">فراموشی رمز عبور؟</a>
                    </div>

                    {{-- Submit --}}
                    <button type="submit" wire:loading.attr="disabled" class="btn btn-primary btn-lg w-full shadow-lg shadow-primary/30 hover:shadow-xl hover:shadow-primary/40 transition-all duration-300 group">
                        <span wire:loading.remove>ورود به سیستم</span>
                        <span wire:loading>
                            <span class="loading loading-spinner loading-sm"></span>
                            در حال ورود...
                        </span>
                    </button>
                </form>

                {{-- Footer --}}
                <p class="text-center text-sm text-base-content/50">
                    برای ثبت‌نام با مدیر سیستم تماس بگیرید
                </p>
            </div>

            {{-- Theme toggle for desktop --}}
            <div class="hidden sm:flex justify-center mt-6">
                <x-theme-selector />
            </div>
        </div>
    </div>
</div>