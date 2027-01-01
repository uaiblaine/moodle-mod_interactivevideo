# FX_compressed_relayed: a gzip body is relayed raw instead of refused.
s/\Qif (strncmp(\E\$body, "\\x1f\\x8b", 2\) === 0\) \{/if (false) {/;
