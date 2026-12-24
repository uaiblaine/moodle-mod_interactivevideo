# IA19_COMPLETION_BUTTON_FIXED_NAME: The completion button keeps the name it had when the page loaded.
BEGIN {
    $from = q~    type="button"
~;
    $to = q~    type="button" aria-label="Toggle"
~;
}
s/\Q$from\E/$to/;
