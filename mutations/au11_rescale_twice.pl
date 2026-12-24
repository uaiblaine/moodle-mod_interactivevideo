# AU11_RESCALE_TWICE: every grade is scaled from the maximum before the change, not from the one it was earned on.
BEGIN {
    $from = q~(float) $grade->rawgrademax,
                    (float) $gradeitem->grademin~;
    $to = q~(float) 100,
                    (float) $gradeitem->grademin~;
}
s/\Q$from\E/$to/;
