<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use MiladRahimi\Jwt\Cryptography\Algorithms\Hmac\HS256;
use MiladRahimi\Jwt\Cryptography\Keys\HmacKey;
use MiladRahimi\Jwt\Parser;

class LoginController extends Controller
{
    public function login(Request $request)
    {
        $token = $request->input('token');
        $key = new HmacKey(config('esmenes.jwt_secret'));
        $signer = new HS256($key);
        $parser = new Parser($signer);
        $claims = $parser->parse($token);

        // Is user already registered in the app?
        $user = User::where('DNI', $claims['DNI'])->first();

        // If it exists, update user data
        if ($user) {
            $user->data = json_encode($claims);
            $user->save();
        } else { // If not, create a new user
            $user = User::create([
                'DNI' => $claims['DNI'],
                'email' => $claims['email'],
                'name' => $claims['nom'],
                'last_name' => $claims['cognoms'],
                'password' => bcrypt(Str::random(16)),
                'data' => json_encode($claims)
            ]);
        }

        // Sanctum only stores token hashes, so existing tokens can't be reused: issue a new one
        $token = $user->createToken('Esmenes')->plainTextToken;

        return redirect(config('esmenes.frontend_url') . '/login?token=' . $token);
    }

    /**
     * Autologin
     */
    public function autologin(Request $request, $token)
    {
        $user = User::where('autologin', $token)->first();

        if (!$user) {
            return response()->json([
                'error' => 'Invalid token'
            ], 401);
        }

        $frontToken = $user->createToken('Esmenes')->plainTextToken;
        return redirect(config('esmenes.frontend_url') . '/login?token=' . $frontToken);
    }

    /**
     * User information
     */
    public function user(Request $request)
    {
        $user = $request->user();
        $user->data = json_decode($user->data);

        return $user;
    }
}
