# SR_NOT_COUNTED: a failed scan is not counted, so the scans never run out.
BEGIN {
    $from = q~                $data->scanfailures = $scanfailures + 1;~;
    $to = q~                $data->scanfailures = $scanfailures;~;
}
s/\Q$from\E/$to/;
