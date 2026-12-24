# A repair asks the license server although another one has just found it unreachable.
s/if \(\$email === null \|\| self::repair_is_backed_off\(\$component\)\) \{/if (\$email === null) {/
