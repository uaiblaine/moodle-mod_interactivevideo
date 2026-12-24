# AU55_BATCH_PUTS_THE_OLD_MAXIMUM_BACK: a later batch of grades writes the maximum of the first.
BEGIN {
    $from = q~            $moduleinstance->grade = $current->grade;
~;
    $to = q~~;
}
s/\Q$from\E/$to/;
