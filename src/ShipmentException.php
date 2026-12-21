<?php

/**
 * -------------------------------------------------------------------------
 * transitmanager plugin for GLPI
 * -------------------------------------------------------------------------
 */

namespace GlpiPlugin\Transitmanager;

/**
 * A refused ship / cancel request, carrying translated, user-facing reasons (unescaped).
 */
final class ShipmentException extends \RuntimeException
{
    /** @var string[] */
    private array $reasons;

    /**
     * @param string[] $reasons
     */
    public function __construct(array $reasons)
    {
        $this->reasons = array_values($reasons);
        parent::__construct(implode("\n", $this->reasons));
    }

    /**
     * @return string[]
     */
    public function getReasons(): array
    {
        return $this->reasons;
    }
}
