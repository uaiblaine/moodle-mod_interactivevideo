# ECY_LOCK_READS_CACHE: under the lock the manifest is read through the cache, which may hold this process's old copy.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~            $previous = self::file_manifest($contenthash);~;
    $to = q~            $previous = self::stored_manifest($contenthash);~;
}
s/\Q$from\E/$to/;
