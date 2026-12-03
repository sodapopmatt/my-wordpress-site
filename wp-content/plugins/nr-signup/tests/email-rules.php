<?php
// Prints NR_Signup_Context::email_rules() as JSON for form.test.js.
define('ABSPATH', __DIR__ . '/');
require dirname(__DIR__) . '/includes/class-nr-signup-context.php';
echo json_encode(NR_Signup_Context::email_rules());
