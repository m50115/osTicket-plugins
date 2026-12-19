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
     * Same gates as scp/staff.inc.php: StaffSession::isValid() (second factor pending, idle timeout, IP binding), an
     * active agent, helpdesk online (non-admins), no forced password change and no pending 2FA setup — the last
     * three answer 403 `forbidden` with details.reason (never 401: the client must not loop through the login).
     * Writes need the native CSRF token (X-CSRFToken); failure is 403 `csrf_invalid`. No token exists in this mode:
     * $req->tokenId stays null; logging out is the native logout, shared with /scp/.
     *
     * Keep-alive: refreshSession() must NOT be used here. Under /api/ (API_SESSION) a regenerated session id is a new
     * record that osTicketSession::pre_save refuses to store, so the agent would lose the /scp/ session too. The
     * session id is never regenerated here; only the idle token and the cookie lifetime are renewed (at most once a
     * minute, and never by the /auth/verify heartbeat).
     * @throws ApiError unauthorized (401) | forbidden (403) | csrf_invalid (403)
     */
    static function authenticateSession(Request $req) {
        global $ost;
        require_once(INCLUDE_DIR . 'class.staff.php');
        require_once(INCLUDE_DIR . 'class.auth.php');
        if (isset($_SESSION['TTD']) && $_SESSION['TTD'] < time())
            throw new ApiError('unauthorized', 'No valid staff session');   // a retired (regenerated) session id
        $staff = \StaffAuthenticationBackend::getUser();
        if (!$staff || !$staff->getId() || !$staff->isActive() || !$staff->isValid())
            throw new ApiError('unauthorized', 'No valid staff session');
        if (!$staff->isAdmin() && $ost && (!$ost->isSystemOnline() || $ost->isUpgradePending()))
            throw new ApiError('forbidden', 'The helpdesk is offline', null, ['reason' => 'helpdesk_offline']);
        // verify (csrf_token) and logout stay reachable so the client can show the reason and close the session.
        if ($req->path !== '/auth/logout' && $req->path !== '/auth/verify') {
            if ($staff->forcePasswdChange())
                throw new ApiError('forbidden', 'A password change is required in the staff panel', null, ['reason' => 'password_change_required']);
            if ($staff->force2faConfig())
                throw new ApiError('forbidden', 'Two-factor configuration is required in the staff panel', null, ['reason' => 'two_factor_setup_required']);
        }
        if ($req->isWrite()) {
            $token = (string) ($_SERVER['HTTP_X_CSRFTOKEN'] ?? '');
            if ($token === '' || !$ost || !$ost->validateCSRFToken($token))
                throw new ApiError('csrf_invalid', 'Missing or invalid CSRF token');
        }
        // No keep-alive for the heartbeat, for logout, or while the id is being retired (TTD set: /scp/ regenerated it;
        // the API must neither re-issue the cookie with the old id nor extend that id).
        if ($req->path !== '/auth/verify' && $req->path !== '/auth/logout' && !isset($_SESSION['TTD'])
                && $staff->session->getLastUpdate($staff->token) + 60 < time()) {
            $staff->token = $staff->getSessionToken();
            \osTicketSession::renewCookie(time(), $staff->getMaxIdleTime());
        }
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
