# AU79_TEACHERS_XP_READS_AS_FULL: A teacher's partial XP reads as all of a lowered worth at the learner's next save.
BEGIN {
    $from = q~                    $overriddenxp,
                    $keptshare
~;
    $to = q~                    $overriddenxp,
                    null
~;
}
s/\Q$from\E/$to/;
