# AU11_RESCALE_TWICE: a grade on the new maximum is scaled by the change again.
BEGIN {
    $from = q~(float) $grade->rawgrademax,
                    (float) $gradeitem->grademin~;
    $to = q~(float) 100,
                    (float) $gradeitem->grademin~;
}
s/\Q$from\E/$to/;
