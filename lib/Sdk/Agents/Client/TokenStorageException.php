<?php

namespace Kinde\KindeSDK\Sdk\Agents\Client;

/**
 * A token response was issued but could not be reliably saved. Treat the token set as a secret.
 */
final class TokenStorageException extends \RuntimeException
{
    private TokenSet $tokens;

    public function __construct(TokenSet $tokens, \Throwable $previous)
    {
        parent::__construct('Could not save the issued agent tokens.', 0, $previous);
        $this->tokens = $tokens;
    }

    public function getTokens(): TokenSet
    {
        return $this->tokens;
    }
}
