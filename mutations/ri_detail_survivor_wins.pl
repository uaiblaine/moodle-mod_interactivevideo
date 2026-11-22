# RI_detail_survivor_wins: The survivor's detail wins whatever the other shows.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~if (self::detail_shows_more_progress($candidate['decoded'], $details[$id]['decoded'])) {~;
    $to = q~if (false) {~;
}
s/\Q$from\E/$to/;
