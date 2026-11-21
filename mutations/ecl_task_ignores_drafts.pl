# ECL_TASK_IGNORES_DRAFTS: the task finds no video still in the uploader's draft area.
BEGIN {
    $from = q~        foreach ([['mod_interactivevideo', 'video'], ['user', 'draft']] as [$component, $filearea]) {~;
    $to = q~        foreach ([['mod_interactivevideo', 'video']] as [$component, $filearea]) {~;
}
s/\Q$from\E/$to/;
