# IA17_DIALOG_WITHOUT_A_NAME: An interaction's report opens a dialog without a name.
BEGIN {
    $from = q~            root.attr('aria-labelledby', `modal-title-${theAnnotation.id}`);
~;
    $to = q~~;
}
s/\Q$from\E/$to/;
