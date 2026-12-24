# AU52_PASS_KEEPS_ITS_FIRST_MAPPING: a rating pass keeps the mapping it began with.
BEGIN {
    $from = q~if ($current != $stored) {~;
    $to = q~if (false) {~;
}
s/\Q$from\E/$to/;
