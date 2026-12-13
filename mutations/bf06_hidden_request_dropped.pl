# bf06_hidden_request_dropped: Never ask the companion for hidden categories.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~'collection' => $collection, 'showhidden' => $showhidden]~;
    $to = q~'collection' => $collection, 'showhidden' => false]~;
}
s/\Q$from\E/$to/;
