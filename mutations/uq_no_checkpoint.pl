# UQ_no_checkpoint: The log pass stores no cursor after its windows.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~            if ($options['checkpoint']) {~;
    $to = q~            if (false) {~;
}
s/\Q$from\E/$to/;
