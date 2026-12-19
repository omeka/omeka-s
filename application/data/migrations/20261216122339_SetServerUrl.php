<?php
namespace Omeka\Db\Migrations;

use Doctrine\DBAL\Connection;
use Laminas\ServiceManager\ServiceLocatorInterface;
use Laminas\View\Helper\ServerUrl;
use Omeka\Db\Migration\ConstructedMigrationInterface;
use Omeka\Settings\Settings;

class SetServerUrl implements ConstructedMigrationInterface
{
    private Settings $settings;
    private ServerUrl $serverUrlHelper;

    public static function create(ServiceLocatorInterface $services)
    {
        return new self($services->get('Omeka\Settings'), $services->get('ViewHelperManager')->get('ServerUrl'));
    }

    public function __construct(Settings $settings, ServerUrl $serverUrlHelper)
    {
        $this->settings = $settings;
        $this->serverUrlHelper = $serverUrlHelper;
    }

    public function up(Connection $conn)
    {
        if (!empty($_SERVER['HTTP_HOST']) || !empty($_SERVER['SERVER_NAME'])) {
            $serverUrl = $this->serverUrlHelper;
            $this->settings->set('server_url', $serverUrl());
        }
    }
}
