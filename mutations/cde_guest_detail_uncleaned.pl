# CDE_guest_detail_uncleaned: Store a guest's posted detail as sent.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~$completion = self::clean_posted_completion_detail($completion);~;
    $to = q~// Not cleaned.~;
}
s/\Q$from\E/$to/;
