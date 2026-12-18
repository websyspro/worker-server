<?php

namespace Websyspro\WorkerServer;

use Websyspro\WorkerServer\Interfaces\ServerTools;
use Websyspro\WorkerServer\Enums\LogContext;
use Websyspro\WorkerServer\RSAKeysGenerator;
use Websyspro\WorkerServer\JwtManager;
use Websyspro\WorkerServer\Container;
use Websyspro\WorkerServer\Request;
use Websyspro\WorkerServer\Response;
use Websyspro\WorkerServer\Logger;
use function defined;
use function in_array;
use function array_search;
use function array_column;
use function stream_select;
use function stream_socket_accept;
use function stream_socket_get_name;
use function stream_set_blocking;
use function stream_socket_server;
use function fread;
use function fwrite;
use function fclose;
use function strpos;
use function substr;
use function strlen;
use function explode;
use function strtolower;
use function trim;
use function time;
use function getmypid;
use function pcntl_fork;
use function pcntl_wait;
use function sleep;
use const WNOHANG;
use const PHP_OS_FAMILY;

abstract class AbstractWorkerServer
{
  public RSAKeysGenerator $rsaKeysGenerator;
  public JwtManager       $jwtManager;
  public ServerTools $serverTools;
  public string $host;
  public int $port;
  public int $apiVersion;
  public int $workers;
  public bool $isWorker;
  public int $keepAliveTimeout;
  public int $maxRequests;
  private mixed $server = null;
  private array $pids = [];

  public function __construct(
  ){
    $this->setEnvInits();
    $this->getServerTools();

    $this->rsaKeysGenerator = new RSAKeysGenerator();
    $this->jwtManager = new JwtManager( 
      $this->rsaKeysGenerator->boot()
    );

    Container::singleton( 
      JwtManager::class, $this->jwtManager
    );
  }

  private function setEnvInits(
  ): void {
    Env::init(
      BASE_DIR . ".env"
    );
  }

  private function getServerTools(
  ): ServerTools|null {
    if( defined( "BASE_DIR" ) === false ){
      return null;
    }

    if( file_exists( BASE_DIR . ".env" )){
      $this->serverTools = new ServerTools( 
        port: (int) getenv( "API_PORT" ),
        apiVersion: (int) getenv( "API_VERSION" ),
        maxRequests: (int) getenv( "API_MAX_REQUESTS" ),
        keepAliveTimeout: (int) getenv( "API_KEEP_ALIVE_TIME_OUT" ),
        isWorker: filter_var( getenv( "API_IS_WORKER" ), FILTER_VALIDATE_BOOLEAN ),
        workers: (int) getenv( "API_WORKERS" ),
      );

      $this->keepAliveTimeout = $this->serverTools->keepAliveTimeout;
      $this->maxRequests = $this->serverTools->maxRequests;
      $this->apiVersion = $this->serverTools->apiVersion;
      $this->port = $this->serverTools->port;
      $this->host = $this->serverTools->host;
      $this->isWorker = $this->serverTools->isWorker;
      $this->workers = $this->serverTools->workers;
    }

    return null;
  }

  private function parseRequest(
    string $buffer
  ): array|null {
    $headerEnd = strpos( $buffer, "\r\n\r\n" );
    if( $headerEnd === false ){
      return null;
    }

    $headerSection = substr( $buffer, 0, $headerEnd );
    $body = substr( $buffer, $headerEnd + 4 );
    $lines = explode( "\r\n", $headerSection );
    $firstLine = array_shift( $lines );
    $parsedHeaders = [];

    foreach( $lines as $line ){
      if (strpos( $line, ":" ) !== false ){
        [ $name, $value ] = explode( ":", $line, 2 );
        $parsedHeaders[ strtolower( trim( $name ))] = trim( $value );
      }
    }

    $contentLength = (int)( $parsedHeaders[ "content-length" ] ?? 0 );
    if( strlen( $body ) < $contentLength ){
      return null; // body incompleto, aguarda mais dados
    }

    return [
      "firstLine" => $firstLine,
      "headers" => $parsedHeaders,
      "body" => substr( $body, 0, $contentLength ),
      "remaining" => substr( $body, $contentLength )
    ];
  }

  abstract protected function handleRequest( Request $request ): Response;

  // Ponto unico de entrada (worker e Apache): responde o preflight
  // OPTIONS e aplica os headers de CORS em todas as respostas
  private function dispatch(
    Request $request
  ): Response {
    $response = $request->method === "OPTIONS"
      ? new Response( 204 )
      : $this->handleRequest( $request );

    return $this->applyCors( $request, $response );
  }

  private function applyCors(
    Request $request,
    Response $response
  ): Response {
    $origin = getenv( "API_CORS_ORIGIN" ) ?: "*";
    $allowHeaders = $request->headers[ "access-control-request-headers" ]
      ?? "Authorization, Content-Type, Accept, X-Requested-With";

    return $response
      ->setHeader( "Access-Control-Allow-Origin", $origin )
      ->setHeader( "Access-Control-Allow-Methods", "GET, POST, PUT, PATCH, DELETE, OPTIONS" )
      ->setHeader( "Access-Control-Allow-Headers", $allowHeaders )
      ->setHeader( "Access-Control-Max-Age", "86400" );
  }
  abstract public function getRoutes(): array;

  private function runWorker(
    int $workerId,
    int $requestCount = 0,
    array $clients = []
  ): void {
    Logger::info( "Worker $workerId iniciado (PID: " . getmypid() . ")", LogContext::Worker );

    while( true ){
      $sockets = array_column( $clients, "socket" );
      $read = [ ...[ $this->server ], ...$sockets];
      $write = null;
      $except = null;

      // stream_select aguarda atividade em qualquer socket (timeout 1s)
      // o timeout de 1s permite verificar conexoes idle periodicamente
      if( stream_select( $read, $write, $except, 1, 0 ) === false ){
        break;
      }

      // Nova conexao chegando no socket servidor
      if( in_array( $this->server, $read )){
        $client = @stream_socket_accept( 
          $this->server, 0
        );

        if( $client ){
          stream_set_blocking(
            $client, false
          );

          $clients[ (int)$client ] = [
            "buffer" => "",
            "socket" => $client,
            "lastActivity" => time()
          ];
            
          $addr = stream_socket_get_name( $client, true );
          Logger::info("[Worker $workerId] Conexao de $addr (total: " . count($clients) . ")", LogContext::Worker);
        }

        unset( $read[ array_search( $this->server, $read )]);
      }

      // Processa clientes com dados prontos para leitura
      foreach( $read as $socket ){
        $id = (int) $socket;
        if( !isset( $clients[ $id ])){
          continue;
        }

        $chunk = fread(
          $socket,
          8192
        );

        if( $chunk === false || $chunk === "" ){
          fclose($socket);
          unset($clients[$id]);
          
          Logger::info("[Worker $workerId] Desconectou (restam: " . count($clients) . ")", LogContext::Worker);
          continue;
        }

        $clients[ $id ][ "buffer" ] .= $chunk;
        $clients[ $id ][ "lastActivity" ] = time();

        // Processa todas as requisicoes completas no buffer (HTTP pipelining)
        while( true ){
          $request = $this->parseRequest(
            $clients[$id]['buffer']
          );

          if( $request === null ){
            break;
          }

          $connection = $request['headers']['connection'] ?? 'keep-alive';
          $keepAlive = strtolower($connection) !== 'close';
          $response = $this->dispatch(new Request($request));

          fwrite( $socket, $response->build( $keepAlive ));

          Logger::info("[Worker $workerId] {$request['firstLine']} (keep-alive: " . ($keepAlive ? 'sim' : 'nao') . ")", LogContext::Worker);

          $clients[$id]['buffer'] = $request['remaining'];

          $requestCount++;
          if( $requestCount >= $this->maxRequests ){
            Logger::warn("[Worker $workerId] Limite de {$this->maxRequests} requisicoes atingido, encerrando...", LogContext::Worker);
            foreach( $clients as $info ){
              fclose($info['socket']);
            }

            exit(0);
          }

          if( $keepAlive === false ){
            fclose($socket);
            unset($clients[$id]);
            break;
          }
        }
      }

      // Fecha conexoes ociosas que ultrapassaram o keep-alive timeout
      $now = time();
      foreach( $clients as $id => $info ){
        if(($now - $info['lastActivity']) >= $this->keepAliveTimeout ){
          fclose($info['socket']);
          unset($clients[$id]);
          
          Logger::warn("[Worker $workerId] Conexao idle fechada por timeout", LogContext::Worker);
        }
      }
    }
  }

  public function start(
  ): void {
    // Modo Apache/CGI — delega ao PHP nativo, sem socket próprio
    if( $this->isWorker === false ){
      $this->startApacheMode();
      return;
    }

    $this->server = stream_socket_server(
      "tcp://{$this->host}:{$this->port}", $errno, $errstr
    );

    if( !$this->server ){
      die( "Erro ao criar servidor: $errstr ($errno)\n" );
    }

    stream_set_blocking(
      $this->server,
      false
    );

    if( PHP_OS_FAMILY === "Windows" ){
      $this->startSingleProcess();
    } else {
      $this->startMultiProcess();
    }
  }

  private function startApacheMode(): void {
    // Monta a Request a partir das variáveis globais do Apache/PHP-FPM
    $method  = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    $uri     = $_SERVER['REQUEST_URI']    ?? '/';
    $headers = [];

    foreach( $_SERVER as $key => $value ){
      if( str_starts_with( $key, 'HTTP_' ) ){
        $name = str_replace( '_', '-', strtolower( substr( $key, 5 ) ) );
        $headers[ $name ] = $value;
      }
    }

    // CONTENT_TYPE e CONTENT_LENGTH nao vem com prefixo HTTP_ no Apache/CGI
    if( isset( $_SERVER['CONTENT_TYPE'] ) ){
      $headers['content-type'] = $_SERVER['CONTENT_TYPE'];
    }

    if( isset( $_SERVER['CONTENT_LENGTH'] ) ){
      $headers['content-length'] = $_SERVER['CONTENT_LENGTH'];
    }

    $body      = file_get_contents( 'php://input' ) ?: '';
    $firstLine = "$method $uri HTTP/1.1";

    $parsed = [
      "firstLine" => $firstLine,
      "headers"   => $headers,
      "body"      => $body,
      "remaining" => ""
    ];

    $request  = new Request( $parsed );
    $response = $this->dispatch( $request );

    // Envia response via Apache
    http_response_code( $response->getStatus() );
    foreach( $response->getHeaders() as $name => $value ){
      header( "$name: $value" );
    }
    
    echo $response->getBody();
  }

  private function startSingleProcess(): void
  {
    Logger::info( "Master PID: " . getmypid(), LogContext::Worker );
    Logger::info( "Porta: {$this->port}", LogContext::Worker );
    Logger::info( "Modo: single-process (Windows)", LogContext::Worker );
    Logger::info( "Keep-Alive: {$this->keepAliveTimeout}s", LogContext::Worker );
    Logger::info( "Server running on http://{$this->host}:{$this->port}", LogContext::Worker );

    $this->runWorker(1);
  }

  private function startMultiProcess(
  ): void {
    if( function_exists( "pcntl_fork" ) && function_exists( "pcntl_wait" ) && defined( "WNOHANG" )){
      Logger::info( "Master PID: " . getmypid(), LogContext::Worker);
      Logger::info( "Porta: {$this->port}", LogContext::Worker );
      Logger::info( "Workers: {$this->workers}", LogContext::Worker );
      Logger::info( "Keep-Alive: {$this->keepAliveTimeout}s", LogContext::Worker );
      Logger::info( "Max Requests: {$this->maxRequests}", LogContext::Worker );
      Logger::info( "Server running on http://{$this->host}:{$this->port}", LogContext::Worker );

      for($i = 0; $i < $this->workers; $i++){
        $pid = pcntl_fork();
        
        if( $pid === -1 ){
          die("Falha ao criar worker $i\n");
        }

        if( $pid === 0 ){
          $this->runWorker($i + 1);
          exit(0);
        }
        
        $this->pids[] = $pid;
      }

      // Loop do master — reinicia workers mortos automaticamente
      while( true ){
        $status = 0;
        $pid = pcntl_wait(
          $status, WNOHANG
        );

        if( $pid > 0 ){
          $idx = array_search(
            $pid, $this->pids
          );

          Logger::warn( "Worker PID $pid morreu, reiniciando...", LogContext::Worker );
          $newPid = pcntl_fork();
          
          if( $newPid === 0 ){
            $this->runWorker($idx + 1);
            exit(0);
          }
          
          $this->pids[$idx] = $newPid;
        }

        sleep(1);
      }

    }
  }
}