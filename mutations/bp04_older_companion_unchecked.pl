# bp04_older_companion_unchecked: Call the companion's image methods without asking whether it has them.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~foreach (self::IMAGE_METHODS as $method) {~;
    $to = q~foreach ([] as $method) {~;
}
s/\Q$from\E/$to/;
