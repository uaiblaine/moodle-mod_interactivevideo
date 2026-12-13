# bp06_maxage_unbounded: Let a browser keep the answer for half the address's life, however long.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~min(self::POSTER_MAXAGE, intdiv(max(0, $lifetime), 2))~;
    $to = q~intdiv(max(0, $lifetime), 2)~;
}
s/\Q$from\E/$to/;
