# VS19_unavailable_told_as_offered: a page is told that a source whose service is off takes URLs.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~'offered' => $isticked && self::available($source, $context),~;
    $to = q~'offered' => $isticked,~;
}
s/\Q$from\E/$to/;
