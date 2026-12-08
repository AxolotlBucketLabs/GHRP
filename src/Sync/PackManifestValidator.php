<?php

declare(strict_types=1);

namespace AxolotlBucketLabs\GHRP\Sync;

use RuntimeException;
use ZipArchive;
use function array_key_exists;
use function count;
use function json_decode;
use function preg_match;
use function strtolower;
use function strlen;
use function substr;
use function trim;
use function usort;
use const JSON_THROW_ON_ERROR;

final class PackManifestValidator{
	public static function validate(string $archivePath, string $expectedUuid, string $expectedVersion) : void{
		$archive = new ZipArchive();
		if($archive->open($archivePath) !== true){
			throw new RuntimeException("The registered resource pack snapshot is not a readable ZIP archive.");
		}
		try{
			$manifestNames = [];
			for($index = 0; $index < $archive->numFiles; ++$index){
				$name = $archive->getNameIndex($index);
				if(is_string($name) && ($name === "manifest.json" || preg_match('#.*/manifest\.json$#', $name) === 1)){
					$manifestNames[] = $name;
				}
			}
			usort($manifestNames, static fn(string $first, string $second) : int => strlen($first) <=> strlen($second));
			$manifestName = $manifestNames[0] ?? null;
			$manifestJson = $manifestName === null ? false : $archive->getFromName($manifestName);
			if(!is_string($manifestJson)){
				throw new RuntimeException("The registered resource pack snapshot has no readable manifest.json.");
			}
			$manifestJson = self::stripJsonComments($manifestJson);
			try{
				$manifest = json_decode($manifestJson, true, 512, JSON_THROW_ON_ERROR);
			}catch(\JsonException){
				throw new RuntimeException("The registered resource pack snapshot has an invalid manifest.json.");
			}
		} finally{
			$archive->close();
		}

		$header = is_array($manifest) ? ($manifest["header"] ?? null) : null;
		$uuid = is_array($header) ? ($header["uuid"] ?? null) : null;
		$version = is_array($header) ? ($header["version"] ?? null) : null;
		if(!is_string($uuid) || strtolower($uuid) !== strtolower($expectedUuid) || !is_array($version) || count($version) !== 3){
			throw new RuntimeException("The resource pack archive no longer matches its registered UUID and version.");
		}
		foreach($version as $part){
			if(!is_int($part) || $part < 0){
				throw new RuntimeException("The resource pack archive no longer matches its registered UUID and version.");
			}
		}
		$versionString = implode(".", $version);
		if($versionString !== $expectedVersion){
			throw new RuntimeException("The resource pack archive no longer matches its registered UUID and version.");
		}
	}

	private static function stripJsonComments(string $json) : string{
		$output = "";
		$inString = false;
		$escaped = false;
		$length = strlen($json);
		for($index = 0; $index < $length; ++$index){
			$current = $json[$index];
			$next = $json[$index + 1] ?? "";
			if($inString){
				$output .= $current;
				if($escaped){
					$escaped = false;
				}elseif($current === "\\"){
					$escaped = true;
				}elseif($current === '"'){
					$inString = false;
				}
				continue;
			}
			if($current === '"'){
				$inString = true;
				$output .= $current;
				continue;
			}
			if($current === "/" && $next === "/"){
				$index += 2;
				while($index < $length && $json[$index] !== "\n" && $json[$index] !== "\r"){
					++$index;
				}
				$output .= "\n";
				continue;
			}
			if($current === "/" && $next === "*"){
				$index += 2;
				while($index < $length && !($json[$index] === "*" && ($json[$index + 1] ?? "") === "/")){
					++$index;
				}
				$index++;
				$output .= " ";
				continue;
			}
			$output .= $current;
		}
		return trim($output);
	}
}
