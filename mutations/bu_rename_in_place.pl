# BU_RENAME_IN_PLACE: a content bank item's packed file is renamed where it lies, so a second item of the same name fails.
BEGIN {
    $from = q~                        $contentbankfile->rename('/' . $newannotation->id . '/', $file->filename);~;
    $to = q~                        $contentbankfile->rename($contentbankfile->get_filepath(), $file->filename);~;
}
s/\Q$from\E/$to/;
