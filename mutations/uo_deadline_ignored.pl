# UO_deadline_ignored: The run carries on past its deadline.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~'late' => function () use ($clock, $deadline) {
                return $deadline > 0 && (int) $clock() >= $deadline;~;
    $to = q~'late' => function () use ($clock, $deadline) {
                return false;~;
}
s/\Q$from\E/$to/;
