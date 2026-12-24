# IA32_FINISHED_WORK_TOLD_ON_RESTART: Restart tells the listeners while a completed card at the side is still on the page.
BEGIN {
    $from = q~announceClosing($('#message.active'), true);~;
    $to = q~announceClosing($('#message.active'));~;
}
s/\Q$from\E/$to/;
