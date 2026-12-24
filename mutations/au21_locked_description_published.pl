# AU21_LOCKED_DESCRIPTION_PUBLISHED: a learner the activity is closed for reads its description.
BEGIN {
    $from = q~$cm->override_customdata('intro', '');~;
    $to = q~~;
}
s/\Q$from\E/$to/;
