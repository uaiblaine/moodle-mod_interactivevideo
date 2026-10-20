# PIC_client_one_letter_search: One character is applied in the browser.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from0 = q~typed.length >= SEARCH_MIN_LENGTH~;
    $to0 = q~typed.length >= 1~;
}
s/\Q$from0\E/$to0/;
