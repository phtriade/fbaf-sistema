<?php
// =========================================================================
// /sys/fn_site.php — Imagens da página inicial (rolagem e destaque do mês)
//
//   /img/rolagem/            fotos do bloco superior
//   /img/destaque/destaque.jpg   foto do destaque
//   /img/destaque/destaque.txt   texto do destaque
// =========================================================================
declare(strict_types=1);

require_once __DIR__ . '/config.php';

const SITE_ROLAGEM_DIR   = __DIR__ . '/../img/rolagem/';
const SITE_DESTAQUE_DIR  = __DIR__ . '/../img/destaque/';
const SITE_IMG_MAX_BYTES = 8 * 1024 * 1024;
const SITE_TEXTO_MAX     = 2000;

/** Nomes dos arquivos de imagem da rolagem, em ordem alfabética. */
function siteRolagemArquivos(): array
{
    if (!is_dir(SITE_ROLAGEM_DIR)) return [];
    $out = [];
    foreach (scandir(SITE_ROLAGEM_DIR) ?: [] as $nome) {
        if (preg_match('/\.(jpe?g|png|webp)$/i', $nome) && is_file(SITE_ROLAGEM_DIR . $nome)) {
            $out[] = $nome;
        }
    }
    return $out;
}

/** Endereço público com versão (evita mostrar imagem antiga guardada). */
function siteImgUrl(string $pasta, string $nome): string
{
    $v = @filemtime(__DIR__ . "/../img/$pasta/$nome") ?: 1;
    return "/img/$pasta/" . rawurlencode($nome) . "?v=$v";
}

function siteDestaqueTexto(): string
{
    $arq = SITE_DESTAQUE_DIR . 'destaque.txt';
    return is_file($arq) ? trim((string) file_get_contents($arq)) : '';
}

function siteGravaDestaqueTexto(string $texto): bool
{
    if (!is_dir(SITE_DESTAQUE_DIR) && !@mkdir(SITE_DESTAQUE_DIR, 0755, true)) return false;
    return file_put_contents(SITE_DESTAQUE_DIR . 'destaque.txt', $texto, LOCK_EX) !== false;
}

/**
 * Valida um upload, reduz para no máximo $larguraMax e grava como JPG.
 * Regravar a imagem também descarta qualquer conteúdo estranho no arquivo.
 *
 * @return string|null  mensagem de erro, ou null se deu certo
 */
function siteSalvarImagem(string $tmp, int $erro, int $tamanho, string $destino, int $larguraMax = 1600): ?string
{
    if ($erro === UPLOAD_ERR_INI_SIZE || $tamanho > SITE_IMG_MAX_BYTES) return 'Imagem maior que o permitido (8 MB).';
    if ($erro !== UPLOAD_ERR_OK) return 'Falha no envio da imagem.';
    if (!function_exists('imagecreatefromjpeg')) return 'O servidor está sem a extensão GD do PHP.';

    $info  = @getimagesize($tmp);
    $tipos = [IMAGETYPE_JPEG => 'imagecreatefromjpeg', IMAGETYPE_PNG => 'imagecreatefrompng', IMAGETYPE_WEBP => 'imagecreatefromwebp'];
    if ($info === false || !isset($tipos[$info[2]])) return 'Envie uma imagem JPG, PNG ou WEBP.';
    if ($info[0] * $info[1] > 40000000) return 'Imagem com resolução grande demais.';

    $img = @$tipos[$info[2]]($tmp);
    if (!$img) return 'Não foi possível ler a imagem.';

    // fotos de celular: respeita a orientação gravada pela câmera
    if ($info[2] === IMAGETYPE_JPEG && function_exists('exif_read_data')) {
        $exif   = @exif_read_data($tmp);
        $angulo = [3 => 180, 6 => -90, 8 => 90][$exif['Orientation'] ?? 0] ?? 0;
        if ($angulo !== 0) $img = imagerotate($img, $angulo, 0);
    }

    $w = imagesx($img);
    $h = imagesy($img);
    $nw = min($w, $larguraMax);
    $nh = max(1, (int) round($h * $nw / $w));

    $saida = imagecreatetruecolor($nw, $nh);
    imagefill($saida, 0, 0, imagecolorallocate($saida, 255, 255, 255)); // PNG transparente
    imagecopyresampled($saida, $img, 0, 0, 0, 0, $nw, $nh, $w, $h);

    $dir = dirname($destino);
    if (!is_dir($dir) && !@mkdir($dir, 0755, true)) return 'Não foi possível criar a pasta de imagens.';
    if (!imagejpeg($saida, $destino, 85)) return 'Não foi possível gravar a imagem.';
    @chmod($destino, 0644);
    return null;
}
