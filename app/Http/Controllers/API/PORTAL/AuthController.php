<?php

namespace App\Http\Controllers\API\PORTAL;

use Illuminate\Http\Request;
use Illuminate\Mail\Message;
use Illuminate\Support\Facades\Auth;
use App\Http\Controllers\API\PORTAL\BaseController as BaseController;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Facades\DB;
use Illuminate\Contracts\Hashing\Hasher as HasherContract;

use App\Models\PORTAL\PortalEduDet;
use App\Models\User;
use App\Models\PORTAL\PortalApp;
use App\Services\Portal\MsTokenVerifier;
use App\Traits\PORTAL\GencodeTraits;

class AuthController extends BaseController
{
    use GencodeTraits;
    public function __construct(HasherContract $hasher)
    {
        $this->hasher = $hasher;
    }
    /**
     * @OA\Post(
     *     path="/api/login",
     *     tags={"Portal"},
     *     @OA\Parameter(
     *         name="username",
     *         in="query",
     *         description="Username of login portal user",
     *         required=true,
     *         @OA\Schema(type="string")
     *     ),
     *     @OA\Parameter(
     *         name="password",
     *         in="query",
     *         description="Password of login portal user",
     *         required=true,
     *         @OA\Schema(type="string", format="password")
     *     ),
     *     @OA\Response(response="200", description="Login portal")
     * )
     */
    public function login(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'username' => 'required',
            'password' => $request->isMSLogin ? '' : 'required'
        ]);

        if ($validator->fails()) {
            return $this->handleError($validator->errors());
        }

        // MS login: the ID token must verify (signature via JWKS, aud, iss, exp)
        // and its user claim must name the requested username. No bypass.
        $msVerified = false;
        if ($request->isMSLogin) {
            $idToken = $request->input('ms_id_token');

            if (!is_string($idToken) || $idToken === '') {
                return $this->handleError([
                    'ms_id_token' => ["Microsoft ID token is required !"]
                ], [], 401);
            }

            try {
                $claims = app(MsTokenVerifier::class)->verify($idToken);
            } catch (\Throwable $e) {
                return $this->handleError([
                    'ms_id_token' => ["Microsoft ID token is invalid !"]
                ], [], 401);
            }

            $claimUsername = $claims['preferred_username']
                ?? $claims['upn']
                ?? $claims['email']
                ?? null;

            if (!is_string($claimUsername) || strcasecmp($claimUsername, (string) $request->username) !== 0) {
                return $this->handleError([
                    'username' => ["Username does not match the Microsoft account !"]
                ], [], 401);
            }

            $msVerified = true;
        }

        $attemptUsername = Auth::attempt(['username' => $request->username, 'password' => $request->password]);
        $attmeptEmail = Auth::attempt(['email' => $request->username, 'password' => $request->password]);
        if ($attemptUsername || $attmeptEmail || $msVerified) {
            $cekUser = User::where('username', $request->username)->first();

            if (!$cekUser) {
                return $this->handleError([
                    'username' => ["User not found !"]
                ], [], 401);
            }

            Auth::loginUsingId($cekUser->id, $request->has('remember') && $request->remember);

            if ($cekUser->is_ms_checking == 1 && $request->isMSLogin !== true && $request->is_mobile !== 1) {
                return $this->handleError([
                    'password' => ["This user set as MS Login only, please login using Microsoft Authentication !"]
                ]);
            }

            // return Auth::check();
            $auth = Auth::user();
            $edu = PortalEduDet::where('u_username', $auth->username)
                ->get()->toArray();

            $dataUsers = User::where('username', $auth->username)->with('fam')->first();

            $username = $auth->username;

            $getRolesGroup = User::where('username', $auth->username)
                ->with([
                    'roles.role.role_app_map' => function ($query) {
                        $query->whereNull('am_app_parent')
                            ->with(['apps']); // Limited eager loading
                    }
                ])
                ->first();

            // return $getRolesGroup;

            // Login lifetime: "keep me signed in" uses the longer TTL.
            $remember = (bool) $request->remember;
            $hours = (float) config($remember ? 'portal.auth_remember_hours' : 'portal.auth_token_hours', $remember ? 24 : 6);
            $expiresAt = now()->addMinutes(max(1, (int) round($hours * 60)));

            $success['token'] = $auth->createToken('LaravelSanctumAuth', ['*'], $expiresAt)->plainTextToken;
            $success['expires_at'] = $expiresAt->toIso8601String();
            $success['rememberme'] = $remember;
            $success['username'] = $auth->username;
            $success['user_det'] = $dataUsers->det;
            $success['edu'] = $edu;
            $success['fam'] = $dataUsers->fam;
            $success['rolesGroup'] = $getRolesGroup;

            // Only expose menus the user's roles grant access to.
            // role_app_map.am_app_id holds the app codes the user may see.
            // Derive from the already-loaded rolesGroup (guaranteed populated),
            // instead of a separate query which may mismatch environments.
            $grantedCodes = [];
            foreach ($getRolesGroup['roles'] ?? [] as $roleMap) {
                foreach ($roleMap['role']['role_app_map'] ?? [] as $ra) {
                    if (!empty($ra['am_app_id'])) {
                        $grantedCodes[] = $ra['am_app_id'];
                    }
                }
            }
            $granted = array_values(array_unique(array_filter($grantedCodes)));

            // Mobile logins only expose the MBL_APP* apps; non-mobile (web)
            // shows all role-granted apps. Both are filtered by role access.
            $isMobile = $request->is_mobile == 1;

            $success['menus'] = PortalApp::where('am_app_parent', null)
                ->when($isMobile, function ($q) {
                    $q->where('am_app_code', 'like', 'MBL_APP%');
                })
                ->when(!empty($granted), function ($q) use ($granted) {
                    $q->whereIn('am_app_code', $granted);
                }, function ($q) {
                    // No granted apps -> show nothing.
                    $q->whereRaw('1 = 0');
                })
                ->with(['childApps' => function ($q) use ($granted) {
                    // Filter children by role access too (only granted apps).
                    if (!empty($granted)) {
                        $q->whereIn('am_app_code', $granted);
                    } else {
                        $q->whereRaw('1 = 0');
                    }
                }])
                ->get();
            $success['is_ms_checking'] = $cekUser->is_ms_checking;
            
            // For checking gencode user update FP
            $dataGencode = $this->getDataGencode(
                'UPDATE_FP', 
                ['pgm_value' => $username], 
                [
                    'ID_MENU' => 'pgm_value2|int'
                ]);
            
            $success['is_fpconf'] = [];
            foreach ($dataGencode as $key => $valueGencode) {
                $success['is_fpconf'][] = app(\App\Http\Controllers\API\PORTAL\FrontPageController::class)->getFPMenu($valueGencode['ID_MENU'])->getOriginalContent()['data'][0] ?? [];
            }

            if (count($getRolesGroup['roles']) === 0) {
                return $this->handleError([
                    'password' => ["This user role not defined, please ask IT MIS to define it first !"]
                ]);
            }

            if ($request->has('is_mobile') && $request->is_mobile === 1) {
                if ($cekUser->is_mobileacc == 0) {
                    return $this->handleError([
                        'password' => ["User not set up as mobile users, please add it on STX-I Portal !"]
                    ]);
                }
            }

            return $this->handleResponse($success, 'User logged-in!');
        } else {
            return $this->handleError([
                'password' => ["User or Password not match !"]
            ]);
        }
    }

    /**
     * @OA\Post(
     *     path="/api/register",
     *     tags={"Portal"},
     *     @OA\Parameter(
     *         name="username",
     *         in="query",
     *         description="Username of login portal user",
     *         required=true,
     *         @OA\Schema(type="string")
     *     ),
     *     @OA\Parameter(
     *         name="email",
     *         in="query",
     *         description="Email of login portal user",
     *         required=true,
     *         @OA\Schema(type="string")
     *     ),
     *     @OA\Parameter(
     *         name="password",
     *         in="query",
     *         description="Password of login portal user",
     *         required=true,
     *         @OA\Schema(type="string", format="password")
     *     ),
     *     @OA\Parameter(
     *         name="confirm_password",
     *         in="query",
     *         description="Password Confirmation of login portal user",
     *         required=true,
     *         @OA\Schema(type="string", format="password")
     *     ),
     *     @OA\Response(response="200", description="Login portal")
     * )
     */
    public function register(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'username' => 'required|unique:users,username',
            'email' => 'required|email|unique:users,email',
            'password' => 'required',
            'password_confirmation' => 'required|same:password',
        ]);

        if ($validator->fails()) {
            return $this->handleError($validator->errors());
        }

        $input = $request->all();
        $input['password'] = bcrypt($input['password']);
        $user = User::create($input);
        $user->det()->create([
            'u_username' => $request->username,
            'pud_first_name' => $request->pud_first_name,
            'pud_last_name' => $request->pud_last_name
        ]);

        $success['token'] = $user->createToken('LaravelSanctumAuth')->plainTextToken;
        $success['username'] = $user->username;

        return $this->handleResponse($success, 'User successfully registered!');
    }

    public function forgot_password(Request $request)
    {
        $input = $request->only('email');
        $validator = Validator::make($input, [
            'email' => "required|email"
        ]);
        if ($validator->fails()) {
            return response()->json($validator->errors());
        }

        $response = Password::sendResetLink($input);

        $message = $response == Password::RESET_LINK_SENT ? 'Mail send successfully' : 'Something went wrong, please contact administrator !!';

        return $this->handleResponse($response, $message);
    }

    /**
     * Revoke the token used for this request (called on logout).
     */
    public function logout(Request $request)
    {
        $bearer = $request->bearerToken();

        if (!empty($bearer)) {
            \Laravel\Sanctum\PersonalAccessToken::findToken($bearer)?->delete();
        }

        try {
            Auth::logout();
        } catch (\Throwable $e) {
            // Session guard may not be active for token-only clients.
        }

        return $this->handleResponse([], 'Logged out');
    }

    /**
     * Slide the expiry of the token used for this request forward.
     * Only a still-valid token can be extended; expired tokens must sign in again.
     */
    public function extendSession(Request $request)
    {
        $bearer = $request->bearerToken();
        $token = !empty($bearer)
            ? \Laravel\Sanctum\PersonalAccessToken::findToken($bearer)
            : null;

        if (!$token || ($token->expires_at && $token->expires_at->isPast())) {
            return $this->handleError('Your session has expired. Please sign in again.', [
                'session' => ['expired'],
            ], 401);
        }

        $hours = (float) config('portal.auth_token_hours', 6);

        if ($token->expires_at && $token->created_at) {
            $originalMinutes = $token->created_at->diffInMinutes($token->expires_at);

            if ($originalMinutes > (float) config('portal.auth_token_hours', 6) * 60) {
                $hours = (float) config('portal.auth_remember_hours', 24);
            }
        }

        $expiresAt = now()->addMinutes(max(1, (int) round($hours * 60)));
        $token->forceFill(['expires_at' => $expiresAt])->save();

        return $this->handleResponse([
            'expires_at' => $expiresAt->toIso8601String(),
        ], 'Session extended');
    }

    public function change_password(Request $request)
    {
        $input = $request->all();
        $rules = array(
            'old_password' => 'required',
            'new_password' => 'required|min:6',
            'confirm_password' => 'required|same:new_password',
        );
        $validator = Validator::make($input, $rules);
        if ($validator->fails()) {
            return $this->handleError('Check your old password.', $validator->errors());
        } else {
            $userid = $request->header('username');
            try {
                $user = User::where('username', $userid)->first();
                if ((Hash::check(request('old_password'), $user->password)) == false) {
                    return $this->handleError('Check your old password.', [
                        'old_password' => ['Check your old password.']
                    ]);
                } else if ((Hash::check(request('new_password'), $user->password)) == true) {
                    return $this->handleError('Please enter a password which is not similar then current password.', [
                        'old_password' => ['Please enter a password which is not similar then current password.']
                    ]);
                } else {
                    User::where('username', $userid)->update(['password' => Hash::make($input['new_password'])]);
                    return $this->handleResponse($user, 'Password updated successfully.');
                }
            } catch (\Exception $ex) {
                if (isset($ex->errorInfo[2])) {
                    $msg = $ex->errorInfo[2];
                } else {
                    $msg = $ex->getMessage();
                }
                $arr = array("status" => 400, "message" => $msg, "data" => array());
            }
        }
        return \Response::json($arr);
    }

    public function submitResetPasswordForm(Request $request, $token)
    {
        $request->validate([
            'email' => 'required|email|exists:users',
            'password' => 'required|string|min:6|confirmed',
            'password_confirmation' => 'required'
        ]);

        $updatePassword = DB::table('password_resets')
            ->where([
                'email' => $request->email
            ])
            ->first();

        if (!$updatePassword || (!$this->hasher->check($request->token, $updatePassword->token))) {
            return $this->handleError('Invalid Token, please request forget password again !!');
        }

        $user = User::where('email', $request->email)
            ->update(['password' => Hash::make($request->password)]);

        DB::table('password_resets')->where(['email' => $request->email])->delete();

        return $this->handleResponse($user, 'Your password has been changed!');
    }
}
