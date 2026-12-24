# AU82_RESULT_DOES_NOT_SAY_IT_LOGGED: The result that completes a content bank item does not say that it brought the answers.
BEGIN {
    $from = q~annotation.answerslogged = Boolean(details.details);~;
    $to = q~annotation.answerslogged = false;~;
}
s/\Q$from\E/$to/;
