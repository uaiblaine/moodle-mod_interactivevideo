# RI_detail_survivor_wins: The survivor's detail wins whatever the other shows.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~if (!isset($details[$id]) || self::detail_shows_more_progress($detail, $details[$id]['decoded'])) {~;
    $to = q~if (!isset($details[$id])) {~;
}
s/\Q$from\E/$to/;
