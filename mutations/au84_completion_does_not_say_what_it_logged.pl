# AU84_COMPLETION_DOES_NOT_SAY_WHAT_IT_LOGGED: A completion by view or by hand passes for one that brought the answers.
BEGIN {
    $from = q~thisItem.answerslogged = completionDetails.hasDetails === true;~;
    $to = q~thisItem.answerslogged = true;~;
}
s/\Q$from\E/$to/;
