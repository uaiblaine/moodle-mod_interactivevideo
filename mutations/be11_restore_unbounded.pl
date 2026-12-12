# be11_restore_unbounded: Ask Bunny about every video a backup names.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~        if (self::$restoreattempts[$restoreid] > self::RESTORE_GRANT_ATTEMPTS) {~;
    $to = q~        if (false) {~;
}
s/\Q$from\E/$to/;
