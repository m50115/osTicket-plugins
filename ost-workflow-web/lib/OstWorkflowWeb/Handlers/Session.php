<?php
namespace OstWorkflowWeb\Handlers;

use OstWorkflowWeb\Request;
use OstWorkflowWeb\Res;
use OstWorkflowWeb\Time;

/** verify (+csrf_token) and logout of the NATIVE session. There is no login route: the agent signs in at /scp/. */
final class Session {
    static function routes() {
        return [
            ['GET',  '/auth/verify', 'verify', ['policy' => 'auth']],
            ['POST', '/auth/logout', 'logout', ['policy' => 'auth', 'idem' => false, 'max_body' => 1024]],
        ];
    }

    static function verify(Request $req) {
        global $ost;
        $idle = (int) $req->staff->getMaxIdleTime();
        return Res::ok([
            'valid'      => true,
            'expires_at' => $idle > 0 ? Time::iso((int) $req->staff->session->getLastUpdate($req->staff->token) + $idle) : null,
            'staff'      => ['id' => (int) $req->staff->getId(), 'username' => $req->staff->getUserName(),
                             'name' => $req->staff->getName()->getOriginal(), 'email' => $req->staff->getEmail()],
            'csrf_token' => $ost->getCSRFToken(),
        ]);
    }

    static function logout(Request $req) {
        $staffId = $req->staff->getId();
        $req->staff->logOut();
        try { \Lock::removeStaffLocks($staffId); } catch (\Throwable $t) { }
        session_unset();
        \osTicketSession::destroyCookie();
        session_destroy();
        return Res::ok(['revoked' => 'session']);
    }
}
