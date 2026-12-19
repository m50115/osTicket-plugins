<?php
namespace OstWorkflowWeb;

/**
 * Opaque pagination cursor codec (base64url of a small JSON). Extracted from V1's Token::b64/unb64, which this plugin
 * does not have (no Bearer tokens). A cursor carries only positions (ids / timestamps), never authority: every page
 * request is re-authorized through the session like any other request.
 */
final class Cursor {
    static function b64($d) { return rtrim(strtr(base64_encode($d), '+/', '-_'), '='); }
    static function unb64($d) { return base64_decode(strtr($d, '-_', '+/')); }
}
