# OVF_card_window_bare: the card's analytics window has no untrimmed case.
BEGIN {
    $from = q~(!$trimmed
                    || (~;
    $to = q~(false
                    || (~;
}
s/\Q$from\E/$to/;
