# AU67_RESTART_LEAVES_MESSAGES: a restart removes the first message alone.
BEGIN {
    $from = q~$('[id="message"]').remove();~;
    $to = q~$('#message').remove();~;
}
s/\Q$from\E/$to/;
