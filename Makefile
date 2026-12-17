# Shortcuts for the Docker environment. Run `make help` to list them.
#
# Optional variables:
#   s=<service>   service for logs and shell   (make logs s=tpvs-queue-worker)
#   ARGS="..."    extra arguments for test, pint (make test ARGS="--filter=Login")

COMPOSE      := docker compose
COMPOSE_PROD := docker compose -f compose.yaml -f compose.prod.yaml
TEST_DB      := tpvs_test

s    ?= tpvs-backend
ARGS ?=
email ?=

.DEFAULT_GOAL := help
.PHONY: help up up-ai down ps logs shell test pint migrate ai-pull prod-config prod-up prod-down prod-ps prod-logs prod-user prod-reset-password tls-certs

help: ## List the available commands
	@grep -E '^[a-z-]+:.*## ' $(MAKEFILE_LIST) | awk -F ':.*## ' '{printf "  make %-12s %s\n", $$1, $$2}'

up: ## Build and start the development stack (without Ollama)
	$(COMPOSE) up -d --build

up-ai: ## Build and start the development stack with the ai profile (Ollama)
	$(COMPOSE) --profile ai up -d --build

down: ## Stop and remove the containers (volumes are kept)
	$(COMPOSE) --profile ai down

ps: ## Show every container, including finished one-shot services
	$(COMPOSE) --profile ai ps -a

logs: ## Follow the logs of a service (s=tpvs-backend by default)
	$(COMPOSE) logs -f --tail=100 $(s)

shell: ## Open a shell in a service (s=tpvs-backend by default)
	$(COMPOSE) exec $(s) sh

test: ## Run the backend suite, always against tpvs_test (creates it if missing)
	$(COMPOSE) exec -T tpvs-postgres sh /docker-entrypoint-initdb.d/01-create-test-db.sh
	$(COMPOSE) exec -T -e DB_DATABASE=$(TEST_DB) tpvs-backend php artisan test $(ARGS)

pint: ## Format backend code with Pint (ARGS="--test app/Foo.php" to check files)
	$(COMPOSE) exec -T tpvs-backend vendor/bin/pint $(ARGS)

migrate: ## Apply pending migrations with the one-shot tpvs-migrate service
	$(COMPOSE) run --rm tpvs-migrate

ai-pull: ## Download the configured Ollama model (ai profile)
	$(COMPOSE) --profile ai run --rm tpvs-ollama-pull

prod-config: ## Validate and print the merged production configuration
	$(COMPOSE_PROD) config

prod-up: ## Build and start the production stack (needs tls/ from make tls-certs)
	@test -f tls/server.crt && test -f tls/server.key || { echo "Missing tls/server.crt or tls/server.key. Run: make tls-certs"; exit 1; }
	$(COMPOSE_PROD) up -d --build

prod-down: ## Stop and remove the production containers (volumes are kept)
	$(COMPOSE_PROD) down

prod-ps: ## Show every production container, including finished one-shot services
	$(COMPOSE_PROD) ps -a

prod-logs: ## Follow the logs of a production service (s=tpvs-backend by default)
	$(COMPOSE_PROD) logs -f --tail=100 $(s)

prod-user: ## Create an EDITOR or VIEWER account, asking for the data interactively
	$(COMPOSE_PROD) exec tpvs-backend php artisan users:create

prod-reset-password: ## Reset a user's password and close their sessions (email=<correo>)
	@test -n "$(email)" || { echo "Usage: make prod-reset-password email=<correo>"; exit 1; }
	$(COMPOSE_PROD) exec tpvs-backend php artisan users:reset-password "$(email)"

tls-certs: ## Create the internal CA (first time only) and the HTTPS certificate for TPVS_HOST
	sh tools/tls/generate-certs.sh

