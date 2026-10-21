# EMB_email_always_searched: The global search matches the address the rows do not carry.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from0 = q~        if ($this->rows->shows_email()) {
            $fields[] = 'u.email';~;
    $to0 = q~        if (true) {
            $fields[] = 'u.email';~;
}
s/\Q$from0\E/$to0/;
