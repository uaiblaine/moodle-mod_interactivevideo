# BF_POSTED_TYPE_KEPT: the submitted data carries the type the browser posted.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~            'type' => $this->authoritative_type(),
~;
    $to = q~~;
}
s/\Q$from\E/$to/;
