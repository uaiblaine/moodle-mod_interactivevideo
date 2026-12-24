# IA06_SHORTCUTS_DO_NOT_WAIT: The shortcuts play the video while an interaction must be completed.
BEGIN {
    $from = q~                if ($controller.hasClass('completion-required')) {~;
    $to = q~                if (false) {~;
}
s/\Q$from\E/$to/;
