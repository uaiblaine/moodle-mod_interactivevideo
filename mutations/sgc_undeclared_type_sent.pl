# SGC_undeclared_type_sent: A row no enabled content type declares reaches the learner whole.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~        if ($handler === null) {
            return null;
        }
        if (method_exists($handler, 'learner_item')) {~;
    $to = q~        if ($handler === null) {
            return $item;
        }
        if (method_exists($handler, 'learner_item')) {~;
}
s/\Q$from\E/$to/;
