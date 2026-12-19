<?php
namespace OstWorkflow;

/**
 * Authentication stage. Login reuses the SCP backends (native, LDAP, OAuth2…)
 * through StaffAuthenticationBackend::process(). Every authenticated request
 * re-reads the Staff (a deactivated agent loses access immediately) and sets
 * osTicket's global $thisstaff BEFORE any core call — Ticket::create,
 * postReply, setStatus, assign, transfer and Task::create all read it
 * (R-C09, PP-06).
 */
final class Auth {
    static function bearer(Request $req) {
        $h = (string) $req->header('Authorization');
        return preg_match('/^Bearer\s+(\S+)$/i', $h, $m) ? $m[1] : null;
    }

    static function authenticate(Request $req) {
        // Web session mode is strictly opt-in and strictly a fallback for requests WITHOUT an Authorization header.
        // Any Authorization header (even an invalid, expired or revoked Bearer) takes the Bearer path below and can
        // never fall through to the session: the mobile contract is unchanged.
        if ($req->header('Authorization') === null && self::isWebSessionRequest($req)) {
            self::authenticateSession($req);
            return;
        }
        $payload = Token::verify(self::bearer($req));
        $staff = \Staff::lookup((int) $payload['id']);
        if (!$staff || !$staff->isActive())
            throw new ApiError('unauthorized', 'Account is not active');
        $req->staff = $staff;
        $req->tokenId = $payload;
        self::bindStaff($staff);
    }

    /** The web client declares itself explicitly; nothing else may use the native session on this API. */
    static function isWebSessionRequest(Request $req) {
        return strtolower(trim((string) $req->header('X-Workflow-Client'))) === 'web';
    }

    /**
     * Web mode (/workflow/ in the same osTicket): the agent is the one already signed in to the native staff panel.
     * StaffSession::isValid() is the same gate scp/staff.inc.php applies (second factor pending, idle timeout, IP
     * binding), and the agent must still be active. Writes need the native CSRF token (X-CSRFToken); a CSRF failure
     * is a 403 `csrf_invalid` (never a 401, so the client does not send the agent back to the login). No token exists
     * in this mode: $req->tokenId stays null, and logging out is the native logout (shared with /scp/).
     * @throws ApiError unauthorized (401) | csrf_invalid (403)
     */
    static function authenticateSession(Request $req) {
        global $ost;
        require_once(INCLUDE_DIR . 'class.staff.php');
        require_once(INCLUDE_DIR . 'class.auth.php');
        $staff = \StaffAuthenticationBackend::getUser();
        if (!$staff || !$staff->getId() || !$staff->isActive() || !$staff->isValid())
            throw new ApiError('unauthorized', 'No valid staff session');
        if ($req->isWrite()) {
            $token = (string) ($_SERVER['HTTP_X_CSRFTOKEN'] ?? '');
            if ($token === '' || !$ost || !$ost->validateCSRFToken($token))
                throw new ApiError('csrf_invalid', 'Missing or invalid CSRF token');
        }
        // Keep-alive like staff.inc.php, except for the heartbeat: /auth/verify must not extend the session.
        if ($req->path !== '/auth/verify')
            $staff->refreshSession();
        $req->staff = $staff;
        $req->tokenId = null;
        $req->sessionAuth = true;
        self::bindStaff($staff);
    }

    static function bindStaff(\Staff $staff) {
        global $thisstaff;
        $thisstaff = $staff;
    }

    /**
     * A1 (MSOLIS 2026-09-28, fail closed): an agent with a second factor cannot log in through this API. The core does
     * not enforce that factor here: process() only flags it in the SCP session ($_SESSION['_auth']['staff']['2fa'],
     * class.auth.php:645-660), which only the panel honours (StaffSession::isValid). Without this check a password alone
     * would yield a token. It runs BEFORE process(), so no token, no API session and no OTP e-mail are produced.
     * @return \Staff
     * @throws ApiError two_factor_required (403)
     */
    static function login($username, $password) {
        require_once(INCLUDE_DIR . 'class.staff.php');
        require_once(INCLUDE_DIR . 'class.auth.php');
        // Same resolution the panel uses (username, e-mail or id).
        if (($known = \Staff::lookup($username)) && self::hasSecondFactor($known))
            throw self::twoFactorRequired();
        $errors = [];
        $result = \StaffAuthenticationBackend::process($username, $password, $errors);
        if (!$result instanceof \AuthenticatedUser && !$result instanceof \Staff && !is_object($result))
            return null;
        $staff = \Staff::lookup($result->getId());
        // Defense in depth: a backend may resolve the account differently from the lookup above.
        if ($staff && self::hasSecondFactor($staff))
            throw self::twoFactorRequired();
        return ($staff && $staff->isActive()) ? $staff : null;
    }

    /** True when the agent has a second-factor backend selected in osTicket (whether or not it is currently registered). */
    static function hasSecondFactor(\Staff $staff) {
        return (string) $staff->get2FABackendId() !== '';
    }

    private static function twoFactorRequired() {
        return new ApiError('two_factor_required',
            'This account has two-factor authentication enabled in osTicket; it cannot sign in through this API');
    }
}
