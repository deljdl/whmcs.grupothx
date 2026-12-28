<?php
if (!defined('WHMCS')) { http_response_code(404); exit; }

// Hestia credentials are kept outside the document root, encrypted by WHMCS.
final class ThxHestiaMailVault
{
    private string $dir;
    private array $identity;
    public function __construct(#[\SensitiveParameter] array $ctx)
    {
        if (!function_exists('encrypt') || !function_exists('decrypt') || !defined('ROOT_WHMCS')) {
            throw new ThxHestiaError('Armazenamento criptografado WHMCS indisponível.');
        }
        $home=realpath(dirname(ROOT_WHMCS));
        if ($home===false || !is_dir($home)) throw new ThxHestiaError('Diretório privado indisponível.');
        $this->dir=$home.'/.thx-hestia-mail';
        if (!is_dir($this->dir) && !@mkdir($this->dir,0700) && !is_dir($this->dir)) {
            throw new ThxHestiaError('Não foi possível criar o armazenamento privado.');
        }
        clearstatcache(true,$this->dir);
        if (is_link($this->dir) || !is_dir($this->dir) || (fileperms($this->dir)&0777)!==0700
            || fileowner($this->dir)!==fileowner($home)) {
            throw new ThxHestiaError('Armazenamento de senhas exige diretório privado 0700.');
        }
        $this->identity=['service'=>$ctx['serviceid'],'server'=>$ctx['serverid'],'host'=>$ctx['host'],
            'domain'=>$ctx['domain'],'user'=>$ctx['username'],'binding'=>thxHestiaBinding($ctx)];
    }
    private function path(string $name): string
    {
        return $this->dir.'/'.hash('sha256',json_encode([$this->identity,$name],JSON_THROW_ON_ERROR)).'.enc';
    }
    private function identity(string $name,array $row): array
    {
        if (!is_string($row['DATE'] ?? null) || !is_string($row['TIME'] ?? null)
            || !preg_match('/^\d{4}-\d{2}-\d{2}$/D',$row['DATE'])
            || !preg_match('/^\d{2}:\d{2}:\d{2}$/D',$row['TIME'])) {
            throw new ThxHestiaError('Identidade da caixa postal não confirmada.');
        }
        return [$this->identity,$name,$row['DATE'],$row['TIME']];
    }
    private function safePath(string $path): bool
    {
        clearstatcache(true,$path);
        return !is_link($path) && (!file_exists($path) ||
            (is_file($path) && fileowner($path)===fileowner($this->dir) && (fileperms($path)&0777)===0600));
    }
    public function has(string $name,array $row): bool { return $this->get($name,$row)!==null; }
    public function get(string $name,array $row): ?string
    {
        $path=$this->path($name);
        if (!$this->safePath($path) || !is_file($path) || filesize($path)>16384) return null;
        try {
            $cipher=file_get_contents($path);
            if (!is_string($cipher) || $cipher==='') return null;
            $data=json_decode(decrypt($cipher),true,16,JSON_THROW_ON_ERROR);
            if (($data['identity'] ?? null)!==$this->identity($name,$row)
                || !is_string($data['password'] ?? null) || $data['password']==='') return null;
            return $data['password'];
        } catch (Throwable $e) { return null; }
    }
    public function check(): void
    {
        $probe=bin2hex(random_bytes(16));
        $cipher=encrypt($probe);
        if (!is_string($cipher) || $cipher===$probe || decrypt($cipher)!==$probe) {
            throw new ThxHestiaError('Criptografia WHMCS não confirmada.');
        }
    }
    public function forget(string $name): void
    {
        $path=$this->path($name);
        if (!$this->safePath($path) || (is_file($path) && !unlink($path))) throw new ThxHestiaError('Não foi possível atualizar a senha salva.');
    }
    public function save(string $name,array $row,#[\SensitiveParameter] string $password): void
    {
        $path=$this->path($name);
        if (!$this->safePath($path)) throw new ThxHestiaError('Arquivo de senha inseguro.');
        $plain=json_encode(['identity'=>$this->identity($name,$row),'password'=>$password],JSON_THROW_ON_ERROR);
        $cipher=encrypt($plain);
        if (!is_string($cipher) || $cipher===$plain || decrypt($cipher)!==$plain) throw new ThxHestiaError('Criptografia WHMCS falhou.');
        $tmp=tempnam($this->dir,'.tmp-');
        if ($tmp===false) throw new ThxHestiaError('Não foi possível gravar a senha criptografada.');
        try {
            if (!chmod($tmp,0600) || file_put_contents($tmp,$cipher,LOCK_EX)!==strlen($cipher)
                || !$this->safePath($path) || !rename($tmp,$path)) throw new ThxHestiaError('Não foi possível gravar a senha criptografada.');
        } finally { if (is_file($tmp)) @unlink($tmp); }
    }
    private function ratePath(string $name): string
    {
        return $this->path($name).'.rate.json';
    }
    public function saveRate(string $name,array $row,string $rate): void
    {
        if(!preg_match('/^[1-9][0-9]{0,8}$/D',$rate))throw new ThxHestiaError('Limite anterior inválido; não foi possível bloquear sem perder a configuração.');
        $path=$this->ratePath($name);
        if(!$this->safePath($path))throw new ThxHestiaError('Arquivo de limite anterior inseguro.');
        $plain=json_encode(['identity'=>$this->identity($name,$row),'rate'=>$rate],JSON_THROW_ON_ERROR);
        $tmp=tempnam($this->dir,'.rate-');
        if($tmp===false)throw new ThxHestiaError('Não foi possível guardar o limite anterior.');
        try{
            if(!chmod($tmp,0600)||file_put_contents($tmp,$plain,LOCK_EX)!==strlen($plain)||!$this->safePath($path)||!rename($tmp,$path))
                throw new ThxHestiaError('Não foi possível guardar o limite anterior.');
        }finally{if(is_file($tmp))@unlink($tmp);}
    }
    public function getRate(string $name,array $row): ?string
    {
        $path=$this->ratePath($name);
        if(!$this->safePath($path))throw new ThxHestiaError('Arquivo de limite anterior inseguro.');
        if(!is_file($path))return null;
        if(filesize($path)>4096)throw new ThxHestiaError('Limite anterior não confirmado.');
        try{$data=json_decode((string)file_get_contents($path),true,16,JSON_THROW_ON_ERROR);}
        catch(Throwable $e){throw new ThxHestiaError('Limite anterior não confirmado.');}
        if(!is_array($data)||!is_array($data['identity']??null)||!is_string($data['rate']??null)||!preg_match('/^[1-9][0-9]{0,8}$/D',$data['rate']))
            throw new ThxHestiaError('Limite anterior não confirmado.');
        if($data['identity']!==$this->identity($name,$row))return null;
        return $data['rate'];
    }
    public function forgetRate(string $name): void
    {
        $path=$this->ratePath($name);
        if(!$this->safePath($path)||(is_file($path)&&!unlink($path)))throw new ThxHestiaError('Não foi possível limpar o limite anterior.');
    }
    public function locked(callable $op)
    {
        $path=$this->dir.'/'.hash('sha256',json_encode($this->identity,JSON_THROW_ON_ERROR)).'.lock';
        if (!$this->safePath($path)) throw new ThxHestiaError('Bloqueio de operações indisponível.');
        $old=umask(0077);
        try {$f=fopen($path,'c');} finally {umask($old);}
        if (!$f) throw new ThxHestiaError('Bloqueio de operações indisponível.');
        try {
            if (!$this->safePath($path) || !flock($f,LOCK_EX|LOCK_NB)) throw new ThxHestiaError('Outra operação está em andamento. Atualize a lista.');
            return $op();
        } finally {flock($f,LOCK_UN);fclose($f);}
    }
}
