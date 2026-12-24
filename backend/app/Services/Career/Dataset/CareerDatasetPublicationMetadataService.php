<?php

declare(strict_types=1);

namespace App\Services\Career\Dataset;

use App\DTO\Career\CareerDatasetPublicationMetadata;

final class CareerDatasetPublicationMetadataService
{
    public const DATASET_KEY = CareerFullDatasetAuthorityBuilder::DATASET_KEY;

    public const DATASET_SCOPE = CareerFullDatasetAuthorityBuilder::DATASET_SCOPE;

    public function build(): CareerDatasetPublicationMetadata
    {
        return new CareerDatasetPublicationMetadata(
            datasetKey: self::DATASET_KEY,
            datasetScope: self::DATASET_SCOPE,
            publisher: [
                'name' => 'FermatMind',
                'url' => 'https://fermatmind.com',
            ],
            license: [
                'name' => 'Proprietary Dataset License',
                'url' => 'https://fermatmind.com/en/datasets/occupations#license',
                'summary' => 'Public display allowed. Redistribution and mirrored republication require explicit permission.',
            ],
            usage: [
                'summary' => 'Public viewing and on-site exploration allowed; redistribution, bulk extraction, and mirrored republication require explicit permission.',
                'allowed_for_public_display' => true,
                'allowed_for_download' => false,
            ],
            distribution: [
                'access_mode' => 'landing_page_only',
                'download_url' => null,
                'format' => [],
                'methodology_url' => 'https://fermatmind.com/en/datasets/occupations/method',
                'documentation_url' => 'https://fermatmind.com/en/datasets/occupations',
            ],
        );
    }
}
