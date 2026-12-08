<?php

declare(strict_types=1);

$root = dirname(__DIR__);
$paths = [$root . "/src", $root . "/tests", $root . "/scripts"];
$checked = 0;
foreach($paths as $path){
	if(!is_dir($path)){
		continue;
	}
	$files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($path));
	foreach($files as $file){
		if(!$file instanceof SplFileInfo || !$file->isFile() || $file->getExtension() !== "php"){
			continue;
		}
		$source = file_get_contents($file->getPathname());
		if($source === false){
			fwrite(STDERR, "Unable to read " . $file->getPathname() . "\n");
			exit(1);
		}
		try{
			token_get_all($source, TOKEN_PARSE);
		}catch(ParseError $error){
			fwrite(STDERR, $file->getPathname() . ": " . $error->getMessage() . "\n");
			exit(1);
		}
		++$checked;
	}
}

fwrite(STDOUT, "Syntax valid in $checked PHP files.\n");
