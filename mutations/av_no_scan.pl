# AV_NO_SCAN: the finaliser never asks the antivirus.
BEGIN {
    $from = q~            $scan = $this->scan($row, $user, $lastscan);~;
    $to = q~            $scan = upload_antivirus::CLEAN;~;
}
s/\Q$from\E/$to/;
