BEGIN {
    $from = q~if (!$session || (int) $session->userid !== $userid || ~;
    $to = q~if (!$session || ~;
}
s/\Q$from\E/$to/;
