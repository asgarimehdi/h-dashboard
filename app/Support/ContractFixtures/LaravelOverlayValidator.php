<?php

namespace App\Support\ContractFixtures;

use JsonException;

/**
 * Validates Laravel-only synthetic Person profiles and lookup definitions.
 *
 * This class is intentionally database-independent. It never resolves lookup
 * IDs or consults existing rows in the application database.
 */
final class LaravelOverlayValidator
{
    private const LOOKUPS = ['tahsils', 'estekhdams', 'radifs', 'semats'];

    /**
     * @param  array<string, mixed>  $fixture
     * @return array{valid: bool, errors: list<array{path: string, code: string, message: string}>}
     */
    public function validateJson(string $json, array $fixture): array
    {
        try {
            $overlay = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {

            return $this->result([[
                'path' => '/',
                'code' => 'invalid_json',
                'message' => 'Laravel overlay content is not valid JSON.',
            ]]);
        }

        if (is_array($overlay) === false || array_is_list($overlay)) {

            return $this->result([[
                'path' => '/',
                'code' => 'root_type',
                'message' => 'Laravel overlay root must be a JSON object.',
            ]]);
        }

        return $this->validate($overlay, $fixture);
    }

    /**
     * @param  array<string, mixed>  $overlay
     * @param  array<string, mixed>  $fixture
     * @return array{valid: bool, errors: list<array{path: string, code: string, message: string}>}
     */
    public function validate(array $overlay, array $fixture): array
    {
        $errors = [];

        if (($overlay['schema_version'] ?? null) !== '1.0.0') {
            $errors[] = $this->issue('/schema_version', 'schema_version', 'Expected overlay schema version 1.0.0.');
        }

        if (($overlay['adapter'] ?? null) !== 'laravel-current-core') {
            $errors[] = $this->issue('/adapter', 'adapter', 'Expected adapter laravel-current-core.');
        }

        $fixtureAccounts = [];
        foreach (($fixture['aliases']['accounts'] ?? []) as $account) {
            if (is_array($account) && is_string($account['alias'] ?? null)) {
                $fixtureAccounts[$account['alias']] = true;
            }
        }

        $fixtureUnits = [];
        foreach (($fixture['aliases']['units'] ?? []) as $unit) {
            if (is_array($unit) && is_string($unit['alias'] ?? null)) {
                $fixtureUnits[$unit['alias']] = true;
            }
        }

        $lookupAliases = [];
        foreach (self::LOOKUPS as $lookup) {
            $entries = $overlay['lookups'][$lookup] ?? null;
            if (is_array($entries) === false || array_is_list($entries) === false || $entries === []) {
                $errors[] = $this->issue('/lookups/'.$lookup, 'lookup_list', 'Expected a non-empty list of explicit lookup rows.');

                continue;
            }

            foreach ($entries as $index => $entry) {
                $path = '/lookups/'.$lookup.'/'.$index;
                if (is_array($entry) === false) {
                    $errors[] = $this->issue($path, 'type', 'Expected a lookup object.');

                    continue;
                }

                $alias = $entry['alias'] ?? null;
                if (is_string($alias) === false || preg_match('/\A[A-Za-z][A-Za-z0-9_.-]{0,63}\z/D', $alias) !== 1) {
                    $errors[] = $this->issue($path.'/alias', 'alias_format', 'Expected a valid lookup alias.');

                    continue;
                }

                if (isset($lookupAliases[$lookup][$alias])) {
                    $errors[] = $this->issue($path.'/alias', 'duplicate_alias', 'Lookup alias is duplicated.');

                    continue;
                }
                $lookupAliases[$lookup][$alias] = true;

                if (is_string($entry['name'] ?? null) === false || trim($entry['name']) === '') {
                    $errors[] = $this->issue($path.'/name', 'required', 'Lookup name must be a non-empty string.');
                }
            }
        }

        $profiles = $overlay['accounts'] ?? null;
        if (is_array($profiles) === false || array_is_list($profiles) === false) {
            $errors[] = $this->issue('/accounts', 'profile_list', 'Expected a list of Person profiles.');

            return $this->result($errors);
        }

        $profileAccounts = [];
        $nationalCodes = [];

        foreach ($profiles as $index => $profile) {
            $path = '/accounts/'.$index;
            if (is_array($profile) === false) {
                $errors[] = $this->issue($path, 'type', 'Expected a Person profile object.');

                continue;
            }

            $account = $profile['account'] ?? null;
            if (is_string($account) === false || isset($fixtureAccounts[$account]) === false) {
                $errors[] = $this->issue($path.'/account', 'unknown_account', 'Profile must reference an Account alias in the shared fixture.');
            } elseif (isset($profileAccounts[$account])) {
                $errors[] = $this->issue($path.'/account', 'duplicate_profile', 'Each Account must have exactly one Person profile.');
            } else {
                $profileAccounts[$account] = true;
            }

            $nCode = $profile['n_code'] ?? null;
            if (is_string($nCode) === false || preg_match('/\A\d{10}\z/D', $nCode) !== 1) {
                $errors[] = $this->issue($path.'/n_code', 'n_code_format', 'Expected a 10-digit synthetic national code.');
            } elseif (isset($nationalCodes[$nCode])) {
                $errors[] = $this->issue($path.'/n_code', 'duplicate_n_code', 'Synthetic national codes must be unique within the overlay.');
            } else {
                $nationalCodes[$nCode] = true;
            }

            foreach (['f_name', 'l_name'] as $field) {
                if (is_string($profile[$field] ?? null) === false || trim($profile[$field]) === '') {
                    $errors[] = $this->issue($path.'/'.$field, 'required', 'Expected a non-empty synthetic name.');
                }
            }

            foreach (['tahsil', 'estekhdam', 'radif', 'semat'] as $field) {
                $lookup = match ($field) {
                    'tahsil' => 'tahsils',
                    'estekhdam' => 'estekhdams',
                    'radif' => 'radifs',
                    'semat' => 'semats',
                };
                $alias = $profile[$field] ?? null;
                if (is_string($alias) === false || isset($lookupAliases[$lookup][$alias]) === false) {
                    $errors[] = $this->issue($path.'/'.$field, 'unknown_lookup', 'Profile must reference a declared '.$lookup.' alias.');
                }
            }

            $unit = $profile['person_unit'] ?? null;
            if (is_string($unit) === false || isset($fixtureUnits[$unit]) === false) {
                $errors[] = $this->issue($path.'/person_unit', 'unknown_unit', 'Person unit must reference a Unit alias in the shared fixture.');
            }
        }

        foreach (array_keys($fixtureAccounts) as $account) {
            if (isset($profileAccounts[$account]) === false) {
                $errors[] = $this->issue('/accounts', 'missing_profile', 'Missing Person profile for Account '.$account.'.');
            }
        }

        return $this->result($errors);
    }

    /**
     * @return array{path: string, code: string, message: string}
     */
    private function issue(string $path, string $code, string $message): array
    {
        return compact('path', 'code', 'message');
    }

    /**
     * @param  list<array{path: string, code: string, message: string}>  $errors
     * @return array{valid: bool, errors: list<array{path: string, code: string, message: string}>}
     */
    private function result(array $errors): array
    {
        return [
            'valid' => $errors === [],
            'errors' => $errors,
        ];
    }
}
