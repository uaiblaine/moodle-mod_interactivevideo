# AV_NO_USER: the scan runs as the cron process's user, whom core names in the incident.
BEGIN {
    $from = q~            \core\session\manager::set_user(clone $user);~;
    $to = q~            $user = $user;~;
}
s/\Q$from\E/$to/;
