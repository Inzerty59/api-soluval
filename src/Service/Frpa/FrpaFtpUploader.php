<?php

namespace App\Service\Frpa;

use Psr\Log\LoggerInterface;

/** Dépôt FTP (port 21) à la racine du serveur FRPA, via l'extension curl (pas d'extension ftp dans l'image). */
class FrpaFtpUploader
{
    public function __construct(
        private string $host,
        private string $username,
        private string $password,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * Envoi sous un nom .tmp puis renommage : FRPA importe tout .csv présent toutes les 5 min,
     * il ne doit jamais voir un fichier partiel.
     *
     * @throws \RuntimeException
     */
    public function upload(string $localPath, string $remoteName): void
    {
        $tmpName = $remoteName . '.tmp';
        $in = fopen($localPath, 'r');
        if ($in === false) {
            throw new \RuntimeException('Lecture impossible : ' . $localPath);
        }

        $ch = curl_init('ftp://' . $this->host . '/' . rawurlencode($tmpName));
        curl_setopt_array($ch, [
            CURLOPT_USERNAME => $this->username,
            CURLOPT_PASSWORD => $this->password,
            CURLOPT_UPLOAD => true,
            CURLOPT_INFILE => $in,
            CURLOPT_INFILESIZE => filesize($localPath),
            CURLOPT_POSTQUOTE => ['RNFR ' . $tmpName, 'RNTO ' . $remoteName],
            CURLOPT_CONNECTTIMEOUT => 30,
            CURLOPT_TIMEOUT => 600,
        ]);

        $ok = curl_exec($ch);
        $error = curl_error($ch);
        curl_close($ch);
        fclose($in);

        if ($ok === false) {
            throw new \RuntimeException('Envoi FTP FRPA échoué : ' . $error);
        }

        $this->logger->info('[FRPA] Fichier déposé', ['remote' => $remoteName, 'bytes' => filesize($localPath)]);
    }
}
