# AU68_RESTART_KEEPS_THE_CLOSED_PANEL: a restart leaves the strips of a closed side panel.
BEGIN {
    $from = q~message that is gone.
                $('#annotation-sidebar, #annotation-toggle').remove();~;
    $to = q~message that is gone.~;
}
s/\Q$from\E/$to/;
