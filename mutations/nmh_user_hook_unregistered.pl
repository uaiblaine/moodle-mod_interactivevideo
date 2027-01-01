# NMH_user_hook_unregistered: The account's deletion is not heard.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~    [
        'hook' => \core_user\hook\before_user_deleted::class,
        'callback' => \mod_interactivevideo\hook_callbacks::class . '::delete_reconcile_retries',
        'priority' => 0,
    ],
~;
    $to = q~~;
}
s/\Q$from\E/$to/;
