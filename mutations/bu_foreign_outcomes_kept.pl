# BU_FOREIGN_OUTCOMES_KEPT: an imported interaction keeps the outcome links of another course.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~\\mod_interactivevideo\\local\\outcome_mapping::restrict_to_course(
                    is_scalar($advanced) ? (string) $advanced : null,
                    (int) $cm->course
                );~;
    $to = q~is_scalar($advanced) ? (string) $advanced : null;~;
}
s/\Q$from\E/$to/;
