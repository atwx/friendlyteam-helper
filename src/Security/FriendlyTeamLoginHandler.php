<?php

declare(strict_types=1);

namespace Atwx\FriendlyTeam\Security;

use SilverStripe\Control\Controller;
use SilverStripe\Control\RequestHandler;

class FriendlyTeamLoginHandler extends RequestHandler
{
    private static array $url_handlers = [
        '' => 'login',
    ];

    private static array $allowed_actions = [
        'login',
        'LoginForm',
    ];

    public function __construct(private string $link, private FriendlyTeamAuthenticator $authenticator)
    {
        parent::__construct();
    }

    public function link($action = null): string
    {
        return $action ? Controller::join_links($this->link, $action) : $this->link;
    }

    public function login(): array
    {
        return ['Form' => $this->loginForm()];
    }

    public function loginForm(): FriendlyTeamLoginForm
    {
        return FriendlyTeamLoginForm::create($this, get_class($this->authenticator), 'LoginForm');
    }
}
