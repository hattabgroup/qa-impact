<?php

declare(strict_types=1);

namespace QaImpact\Index\Extraction;

/**
 * An extractor for code a project writes, not for third-party code: IndexSettings gives it no file
 * under vendor/ except those of the project's own packages, the ones vendor.diff_packages or
 * vendor.use_installed names. A Magento vendor/ holds thousands of scripts, and its classes name
 * its own scripts.
 */
interface ProjectCodeExtractor extends FileExtractor {}
