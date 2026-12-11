<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Requests\V1\Social\SocialLoginRequest;
use App\Http\Resources\V1\Company\CompanyDetailsResource;
use App\Http\Resources\V1\Jobseeker\JobseekerDetailsResource;
use App\Http\Resources\V1\User\UserDetailsResources;
use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Redis;
use Laravel\Socialite\Facades\Socialite;

class SocialLoginController extends BaseController
{
    // this function is used for the social login
    public function login(SocialLoginRequest $request)
    {
        try {
            $lang = $request->header('Accept-Language')
                ? $request->header('Accept-Language')
                : 'en';
            $provider = $request->provider;
            $parameters = ['access_type' => 'offline'];
            $username = null;
            $token = $request->token;
            // this is for google
            if ($provider == 'GOOGLE') {
                $providerID = 'google_id';
                $google = Socialite::driver('google')->with($parameters)->scopes(['email', 'phone'])->stateless()->userFromToken($token);
                $email = $google->getEmail();
                $phone = isset($google->user['phone']) ? $google->user['phone'] : null;
                $id = $google->getId();
                $username = ($google->name) ? $google->name : null;
            } elseif ($provider == 'FACEBOOK') {
                $providerID = 'facebook_id';
                $appId = (string) config('services.facebook.client_id');
                $appSecret = (string) config('services.facebook.client_secret');
                $metadata = Http::withToken($appId.'|'.$appSecret)
                    ->timeout(10)
                    ->get('https://graph.facebook.com/debug_token', ['input_token' => $token])
                    ->json('data');

                if ($appId === '' || $appSecret === '' ||
                    ($metadata['is_valid'] ?? false) !== true ||
                    ($metadata['type'] ?? null) !== 'USER' ||
                    (string) ($metadata['app_id'] ?? '') !== $appId) {
                    return $this->errors(['message' => 'Invalid Facebook login token.'], 400);
                }

                $facebook = Socialite::driver('facebook')->userFromToken($token);
                $id = $facebook->getId();
                if (!$id || (string) $id !== (string) ($metadata['user_id'] ?? '')) {
                    return $this->errors(['message' => 'Invalid Facebook login token.'], 400);
                }

                $email = $facebook->getEmail();
                $phone = null;
                $username = $facebook->getName();
            } elseif ($provider == 'APPLE') {
                $providerID = 'apple_id';
                $apple = Socialite::driver('apple')->userByIdentityToken($token);
                $claims = $apple->getRaw();
                $allowedAudiences = array_filter([
                    config('services.apple.client_id'),
                    config('services.apple.web_client_id'),
                ]);

                if (!$apple->getId() || empty($claims['exp']) ||
                    !array_intersect($allowedAudiences, (array) ($claims['aud'] ?? []))) {
                    return $this->errors(['message' => 'Invalid Apple login token.'], 400);
                }

                $id = $apple->getId();
                $email = in_array($claims['email_verified'] ?? false, [true, 'true'], true)
                    ? $apple->getEmail()
                    : null;
                $phone = null;
                $username = trim($request->first_name.' '.$request->last_name);
            }

            $user = User::where($providerID, $id)->first();
            if (empty($user)) {
                $input = [
                    'email' => $email,
                    'status' => 1,
                    'phone' => $phone,
                    'user_type' => $request->user_type,
                ];

                $input[$providerID] = $id;

                $us = $email ? User::where('email', $email)->first() : null;

                if ($us && $provider !== 'GOOGLE' && $us->{$providerID} &&
                    (string) $us->{$providerID} !== (string) $id) {
                    return $this->errors(['message' => 'This email is linked to another account with this provider.'], 400);
                }

                if ($us) {
                    $us->update([$providerID => $id]);
                    $user = $us;
                } else {
                    $user = User::create($input);
                }
            }

            $use = Auth::login($user);
            $userLang = 'user_lang_'.$user->id;
            Redis::set($userLang, $lang);
            if (auth()->user()->status === 3) {
                $message['message'] = trans(
                    'lang.user.profile_violation',
                    [],
                    $lang
                );

                return $this->errors($message, 403);
            }
            auth()->user()->status == 2
                ? auth()
                    ->user()
                    ->update(['status' => 1])
                : '';
            $data['user'] = new UserDetailsResources(auth()->user());
            $data['provider'] = $provider;
            $data['username'] = $username;
            $data['isSocialSignup'] = true;
            $data['token'] = $user->createToken('JobMacthy')->plainTextToken;
            if (auth()->user()->user_type == 1) {
                $data['jobseeker'] = (auth()->user()->jobseeker) ? new JobseekerDetailsResource(auth()->user()->jobseeker) : null;
            } else {
                $data['company'] = auth()->user()->company ? new CompanyDetailsResource(auth()->user()->company) : null;
            }

            return $this->success($data, 'Login Successful');
        } catch (\Exception $e) {
            if (in_array($request->provider, ['APPLE', 'FACEBOOK'], true)) {
                return $this->errors(['message' => 'Social login failed.'], 400);
            }

            return $this->errors(['message' => $e->getMessage()], 400);
        }
    }
}
