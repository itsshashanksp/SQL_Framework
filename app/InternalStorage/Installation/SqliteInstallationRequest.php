<?php

require_once __DIR__ . '/SqliteInstallationException.php';
require_once __DIR__ . '/../../Requests/SetupRequestValidator.php';

/** Validated input for the explicit, one-shot SQLite-first installer. */
final class SqliteInstallationRequest
{
    private function __construct(
        public readonly string $destinationPath,
        public readonly string $name,
        public readonly string $username,
        public readonly string $mobile,
        public readonly ?string $email,
        private readonly string $plainTextPassword
    ) {}

    public static function fromArray(array $input): self
    {
        $allowed = ['destinationPath', 'name', 'username', 'mobile', 'email', 'password', 'passwordConfirmation'];
        if (array_diff(array_keys($input), $allowed) !== []) {
            throw new SqliteInstallationException('installation_request_invalid');
        }
        $path = $input['destinationPath'] ?? null;
        if (!is_string($path) || trim($path) === '') {
            throw new SqliteInstallationException('installation_request_invalid');
        }
        try {
            $validated = (new SetupRequestValidator())->validate([
                'action' => 'setup.createAdmin',
                'name' => $input['name'] ?? null,
                'username' => $input['username'] ?? null,
                'mobile' => $input['mobile'] ?? null,
                'email' => $input['email'] ?? null,
                'password' => $input['password'] ?? null,
                'passwordConfirmation' => $input['passwordConfirmation'] ?? null,
            ]);
        } catch (Throwable $exception) {
            throw new SqliteInstallationException('installation_request_invalid', $exception);
        }
        return new self($path, $validated['name'], $validated['username'], $validated['mobile'],
            $validated['email'], $validated['password']);
    }

    public function password(): string
    {
        return $this->plainTextPassword;
    }
}
