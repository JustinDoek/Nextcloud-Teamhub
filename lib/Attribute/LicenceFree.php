<?php
declare(strict_types=1);

namespace OCA\TeamHub\Attribute;

/**
 * Exempts one route from a class-level `#[RequiresLicence]` (v4.21.9).
 *
 * For the reads an unlicensed page still makes to learn that a module is
 * not there: a team's People or Decisions config answers `enabled: false`
 * rather than 403, so the page hides the tab instead of showing an error.
 */
#[\Attribute(\Attribute::TARGET_METHOD)]
final class LicenceFree {
}
