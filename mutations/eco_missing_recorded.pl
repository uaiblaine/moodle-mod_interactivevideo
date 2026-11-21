# ECO_MISSING_RECORDED: a missing binary leaves the marker standing, so the retry finds a day-long error.
BEGIN {
    $from = q~                if (in_array($e->errorcode, ['ffprobemissing', 'ffprobetimeout'], true) || !$recordfailure) {
                    $this->put_back($contenthash, $previous);
~;
    $to = q~                if (in_array($e->errorcode, ['ffprobemissing', 'ffprobetimeout'], true) || !$recordfailure) {
~;
}
s/\Q$from\E/$to/;
