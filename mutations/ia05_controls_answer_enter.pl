# IA05_CONTROLS_ANSWER_ENTER: The controls answer Enter while an interaction must be completed.
BEGIN {
    $from = q~!e.target.closest('.completion-required')~;
    $to = q~e.target.closest('.completion-required')~;
}
s/\Q$from\E/$to/;
