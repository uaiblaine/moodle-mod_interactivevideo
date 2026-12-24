# AU25_SENDER_WITHOUT_OPTIONS: the VdoCipher request sets options of its own.
BEGIN {
    $from = q~$curloptions = \mod_interactivevideo\local\outbound::options([~;
    $to = q~$curloptions = array_merge([~;
}
s/\Q$from\E/$to/;
