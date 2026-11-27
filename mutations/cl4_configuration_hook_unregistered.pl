# CL4_configuration_hook_unregistered: core's course deletion calls another cleanup in its place.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~        'callback' => \mod_interactivevideo\hook_callbacks::class . '::delete_course_configuration',~;
    $to = q~        'callback' => \mod_interactivevideo\hook_callbacks::class . '::delete_course_reconcile_retries',~;
}
s/\Q$from\E/$to/;
