# SGA_learner_item_not_called: A learner receives each row as stored: learner_item() is never called.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~            $row = $handler->learner_item($row, $context);
~;
    $to = q~~;
}
s/\Q$from\E/$to/;
