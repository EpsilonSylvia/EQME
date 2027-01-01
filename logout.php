<?php

/**
 * Ends the session and sends the visitor to the sign-in form.
 *
 * It used to land on index.html. Signing out and being shown the public
 * homepage reads as "something went wrong" rather than "you are signed
 * out", and anybody signing out in order to sign in as someone else then
 * had to find the link themselves.
 */

require_once __DIR__ . "/api/session.php";
start_secure_session();
end_secure_session();
header("Location: login.php");
exit;
