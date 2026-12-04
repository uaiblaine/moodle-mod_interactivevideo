# PB09_secret_overwritten: A secret another process wrote while this one waited for the lock is replaced.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~            if (is_string($stored) && strlen($stored) >= self::MIN_SECRET_LENGTH) {
                return $stored;
            }
~;
    $to = q~~;
}
s/\Q$from\E/$to/;
