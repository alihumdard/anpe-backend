<?php

namespace App\Services;

use App\Mail\VerifyEmailAddress;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * Email confirmation for self-registered accounts — §6.1.
 *
 * Confirming the address and validating the account are two separate
 * steps: the visitor proves the address is theirs, and only then does the
 * file reach a counsellor to accept or refuse.
 */
class EmailVerificationService
{
    /** §17 proposes seven days for an activation code; a confirmation link is shorter-lived. */
    public const VALIDITY_HOURS = 48;

    /** Issues a fresh link and emails it, retiring any link already outstanding. */
    public function send(User $user): void
    {
        $token = Str::random(48);

        // One live link at a time, so an older message cannot confirm an
        // address after the holder has asked for a new one.
        DB::table('email_verification_tokens')
            ->where('user_id', $user->id)
            ->whereNull('used_at')
            ->update(['used_at' => now(), 'updated_at' => now()]);

        DB::table('email_verification_tokens')->insert([
            'user_id' => $user->id,
            'token_hash' => Hash::make($token),
            'expires_at' => now()->addHours(self::VALIDITY_HOURS),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        \Illuminate\Support\Facades\Mail::to($user->email)->send(new VerifyEmailAddress(
            nom: $user->name,
            lien: rtrim((string) config('app.frontend_url'), '/')
                ."/verification-email?token={$token}&email=".urlencode($user->email),
            validiteHeures: self::VALIDITY_HOURS,
        ));
    }

    /**
     * Confirms the address if the link is the live one for it.
     *
     * Returns false for a token that is unknown, spent or expired, without
     * saying which: the three are the same answer to someone guessing.
     */
    public function confirm(string $email, string $token): bool
    {
        $user = User::where('email', $email)->first();

        if ($user === null) {
            return false;
        }

        if ($user->email_verified_at !== null) {
            // Following the same link twice is not an error to the holder,
            // so a token this address has already spent still answers yes.
            //
            // The token is still read. Returning true on the address alone
            // meant any string at all confirmed an address that was already
            // verified, so a mistyped or truncated link reported success
            // instead of saying it was wrong.
            return $this->issuedToUser($user->id, $token);
        }

        $rows = DB::table('email_verification_tokens')
            ->where('user_id', $user->id)
            ->whereNull('used_at')
            ->where('expires_at', '>', now())
            ->get();

        foreach ($rows as $row) {
            if (! Hash::check($token, $row->token_hash)) {
                continue;
            }

            DB::table('email_verification_tokens')
                ->where('id', $row->id)
                ->update(['used_at' => now(), 'updated_at' => now()]);

            $user->forceFill(['email_verified_at' => now()])->save();

            return true;
        }

        return false;
    }

    /**
     * Whether this token was ever issued to this account.
     *
     * Spent and expired rows count here, unlike in confirm(): the question
     * is only whether the holder is following a link we sent them.
     */
    private function issuedToUser(int $userId, string $token): bool
    {
        $rows = DB::table('email_verification_tokens')
            ->where('user_id', $userId)
            ->get();

        foreach ($rows as $row) {
            if (Hash::check($token, $row->token_hash)) {
                return true;
            }
        }

        return false;
    }
}
