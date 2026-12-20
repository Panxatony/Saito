<?php
/**
 * Sent by UsersController::registerSecondFactorFailure() when wrong codes
 * have locked the second step of a login — which only happens to somebody
 * who entered the right password first.
 *
 * @var \App\View\AppView $this
 * @var \App\Model\Entity\User $user
 * @var string $duration how long the lock lasts, in words
 * @var string $forumName
 */
echo __(
    'user.2fa.locked.email.content',
    [
        $forumName,
        $user->get('username'),
        $duration,
    ]
);
echo $this->element('email/text/footer');
