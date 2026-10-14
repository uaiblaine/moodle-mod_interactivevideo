# UR_learner_deadline_ignored: The deadline is checked only between windows.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~                    if (($sweep->late)()) {
                        unset($handled[$key]);~;
    $to = q~                    if (false) {
                        unset($handled[$key]);~;
}
s/\Q$from\E/$to/;
