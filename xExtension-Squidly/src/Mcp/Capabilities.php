<?php
declare(strict_types=1);
namespace Squidly\Mcp;
final class Capabilities extends \Mcp\Schema\ServerCapabilities {
    public function __construct(private readonly bool $enableEvents,bool $enableUi=false){
        parent::__construct(tools:true,toolsListChanged:false,resources:$enableUi,prompts:false,extensions:$enableUi?['io.modelcontextprotocol/ui'=>['mimeTypes'=>['text/html;profile=mcp-app']]]:null);
    }
    // These features are already disabled in the constructor; retain the extension
    // capability when the SDK normalizes capabilities for older transports.
    public function withoutListChanged(): \Mcp\Schema\ServerCapabilities {return $this;}
    public function withoutResourcesSubscribe(): \Mcp\Schema\ServerCapabilities {return $this;}
    public function withoutSessionFeatures(): \Mcp\Schema\ServerCapabilities {return $this;}
    public function jsonSerialize():array{
        $v=parent::jsonSerialize();if($this->enableEvents)$v['events']=(object)[];return $v;
    }
}
