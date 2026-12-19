<?php
namespace OstWorkflowWeb;

/**
 * Session-only authentication (OVERLAY of the 0.3 delta; no Bearer path exists in this plugin).
 * The agent is the one already signed in to /scp/. Same gates as scp/staff.inc.php:
 * StaffSession::isValid (2FA pending, idle timeout, IP binding), active agent, helpdesk online (non-admins),
 * no forced password change, no pending 2FA setup (403 with details.reason, never 401). Writes need X-CSRFToken.
 * The session id is never regenerated here (under API_SESSION a new id is a record osTicketSession refuses to store).
 */
final class Auth {
    static function authenticate(Request $req) {
        global $ost;
        require_once(INCLUDE_DIR . 'class.staff.php');
        require_once(INCLUDE_DIR . 'class.auth.php');
        if (isset($_SESSION['TTD']) && $_SESSION['TTD'] < time())
            throw new ApiError('unauthorized', 'No valid staff session');
        $staff = \StaffAuthenticationBackend::getUser();
        if (!$staff || !$staff->getId() || !$staff->isActive() || !$staff->isValid())
            throw new ApiError('unauthorized', 'No valid staff session');
        if (!$staff->isAdmin() && $ost && (!$ost->isSystemOnline() || $ost->isUpgradePending()))
            throw new ApiError('forbidden', 'The helpdesk is offline', null, ['reason' => 'helpdesk_offline']);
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
        if ($req->path !== '/auth/verify' && $req->path !== '/auth/logout' && !isset($_SESSION['TTD'])
                && $staff->session->getLastUpdate($staff->token) + 60 < time()) {
            $staff->token = $staff->getSessionToken();
            \osTicketSession::renewCookie(time(), $staff->getMaxIdleTime());
        }
        $req->staff = $staff;
        self::bindStaff($staff);
    }

    static function bindStaff(\Staff $staff) {
        global $thisstaff;
        $thisstaff = $staff;
    }
}
