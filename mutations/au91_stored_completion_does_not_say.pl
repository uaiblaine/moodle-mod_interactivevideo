# AU91_STORED_COMPLETION_DOES_NOT_SAY: The player does not tell a stored completion that brought no answers.
BEGIN {
    $from = q~annotation.answerslogged = thisitem.hasDetails;~;
    $to = q~~;
}
s/\Q$from\E/$to/;
